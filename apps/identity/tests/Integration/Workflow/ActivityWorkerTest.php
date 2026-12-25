<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Workflow;

use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use GardenManager\Platform\Observability\Testing\CapturedLog;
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
        $container = self::getContainer();
        $container->get('temporal.runtime');
        $factory = $container->get('temporal.worker_factory');
        self::assertInstanceOf(WorkerFactory::class, $factory);
        $factory->run($tasks);

        return $tasks->results();
    }
}
