<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Workflow;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Temporal\WorkerFactory;

/**
 * What the Temporal worker of identity keeps between two activities of one process.
 */
final class ActivityWorkerTest extends KernelTestCase
{
    private const string LEFT_OPEN = 'A transaction was left open on the tenant connection; it was rolled back.';
    private const array NOTHING = ['tenant' => null, 'open' => false];
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    public function testEachActivityRunsInTheTenantItEntersOnOneConnection(): void
    {
        [$first, $second] = [new Ulid(), new Ulid()];

        $results = self::work(['transaction.settings', (string) $first], ['transaction.settings', (string) $second]);

        self::assertSame($first->toRfc4122(), self::field($results, 0, 'tenant'));
        self::assertSame($second->toRfc4122(), self::field($results, 1, 'tenant'));
        self::assertSame(self::NOTHING, self::field($results, 1, 'found'));
        self::assertSame(self::field($results, 0, 'backend'), self::field($results, 1, 'backend'));
    }

    /**
     * @return iterable<string, array{bool, string|null}>
     */
    public static function endings(): iterable
    {
        yield 'an activity that returns' => [false, null];
        yield 'an activity that fails' => [true, 'The activity fails with its transaction open.'];
    }

    #[DataProvider('endings')]
    public function testTheTransactionAndTheTenantOfAnActivityEndWithIt(bool $fails, ?string $result): void
    {
        $tenant = new Ulid();

        $results = self::work(['transaction.leave-open', (string) new Ulid(), $fails], ['transaction.settings', (string) $tenant]);

        self::assertCount(2, $results);
        self::assertSame($result, $results[0]);
        self::assertContains(self::LEFT_OPEN, CapturedLog::messages());
        self::assertSame(self::NOTHING, self::field($results, 1, 'found'));
        self::assertSame($tenant->toRfc4122(), self::field($results, 1, 'tenant'));
    }

    public function testTheActivityAfterALostConnectionConnectsAgain(): void
    {
        $tenant = new Ulid();

        $results = self::work(['transaction.lose-connection', (string) new Ulid()], ['transaction.settings', (string) $tenant]);

        self::assertCount(2, $results);
        self::assertIsString($results[0]);
        self::assertStringContainsString('terminating connection due to administrator command', $results[0]);
        self::assertSame($tenant->toRfc4122(), self::field($results, 1, 'tenant'));
    }

    public function testTheCommandsOfAnActivityWriteTheirEventsInTheTraceItsWorkflowWasStartedIn(): void
    {
        $probes = [new Ulid(), new Ulid()];
        $tenant = new Ulid();
        $tasks = new ActivityTasks('identity');
        $tasks->addInTrace(self::TRACEPARENT, 'start-probe.record', (string) $tenant, (string) $probes[0]);
        $tasks->add('start-probe.record', (string) $tenant, (string) $probes[1]);

        self::assertSame([(string) $probes[0], 'The outbox requires a valid trace context.'], self::process($tasks));

        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(Connection::class, $connection);
        $context->enter($tenant);
        self::assertSame(
            [$probes[0]->toRfc4122() => self::TRACEPARENT],
            $transaction->run(static fn(): array => $connection->fetchAllKeyValue('SELECT aggregateid, traceparent FROM outbox WHERE aggregate_version = 2')),
        );
    }

    /**
     * @param list<mixed> $results
     */
    private static function field(array $results, int $activity, string $name): mixed
    {
        self::assertArrayHasKey($activity, $results);
        $result = $results[$activity];
        self::assertIsArray($result);
        self::assertArrayHasKey($name, $result);

        return $result[$name];
    }

    /**
     * Runs the activities one after the other in the worker of the kernel.
     *
     * @param array{string, 1?: mixed, 2?: mixed} ...$activities
     *
     * @return list<mixed>
     */
    private static function work(array ...$activities): array
    {
        $tasks = new ActivityTasks('identity');
        foreach ($activities as $activity) {
            $tasks->add(...$activity);
        }

        return self::process($tasks);
    }

    /**
     * @return list<mixed>
     */
    private static function process(ActivityTasks $tasks): array
    {
        $container = self::getContainer();
        $container->get('temporal.runtime');
        $factory = $container->get('temporal.worker_factory');
        self::assertInstanceOf(WorkerFactory::class, $factory);
        $factory->run($tasks);

        return $tasks->results();
    }
}
