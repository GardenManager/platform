<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Workflow;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Types\Types;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\Tests\Fixture\Workflow\RecordedPayload;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Temporal\Activity\ExecutionRecords;
use GardenManager\Platform\Temporal\Activity\ExpiredExecutions;
use GardenManager\Platform\Temporal\Activity\PurgeExecutionsCommand;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Temporal\Activity\ActivityInfo;
use Temporal\Workflow\WorkflowExecution;

/**
 * The records of activities of identity through the tenant connection of the app role.
 */
#[CoversClass(ExecutionRecords::class)]
#[CoversClass(ExpiredExecutions::class)]
#[CoversClass(PurgeExecutionsCommand::class)]
final class ExecutionRecordsTest extends KernelTestCase
{
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->tenant = new Ulid();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function results(): iterable
    {
        $tenant = new Ulid();
        $user = Uuid::v5(Uuid::v4(), 'user');
        $at = new DateTimeImmutable('2026-12-25T10:11:12+00:00');
        yield 'a ULID' => [$tenant];
        yield 'a principal id' => [$user];
        yield 'an enum' => [TenantStatus::Suspended];
        yield 'a time' => [$at];
        yield 'an integer' => [5];
        yield 'false' => [false];
        yield 'nothing' => [null];
        yield 'a payload class' => [new RecordedPayload($tenant, $user, TenantStatus::Active, 3, true, $at)];
    }

    #[DataProvider('results')]
    public function testAnotherAttemptGetsTheResultAsItWas(mixed $result): void
    {
        $activity = self::activity();
        $runs = 0;
        $work = static function () use (&$runs, $result): mixed {
            ++$runs;

            return $result;
        };

        $first = $this->inTenant($this->tenant, fn(): mixed => $this->records()->once($this->tenant, $activity, $work));
        $second = $this->inTenant($this->tenant, fn(): mixed => $this->records()->once($this->tenant, $activity, $work));

        self::assertSame($result, $first);
        self::assertEquals($result, $second);
        self::assertSame(get_debug_type($result), get_debug_type($second));
        self::assertSame(1, $runs);
    }

    public function testAnotherActivityAndAnotherRunOfTheWorkflowDoTheirOwnWork(): void
    {
        $run = Uuid::v4()->toRfc4122();
        foreach ([self::activity($run, '5'), self::activity($run, '6'), self::activity(id: '5')] as $number => $activity) {
            self::assertSame($number, $this->inTenant($this->tenant, fn(): int => $this->records()->once($this->tenant, $activity, static fn(): int => $number)));
        }

        self::assertSame(['5', '6', '5'], array_column(TenancyRows::activitiesOf($this->tenant), 'activity_id'));
    }

    public function testARecordShowsInItsTenantOnly(): void
    {
        $this->inTenant($this->tenant, fn(): int|string => $this->insert($this->tenant));

        self::assertSame(1, $this->inTenant($this->tenant, $this->visible(...)));
        self::assertSame(0, $this->inTenant(new Ulid(), $this->visible(...)));
        self::assertSame(0, $this->inTenant(null, $this->visible(...)));
    }

    public function testTheAppRoleWritesNoRecordOfAnotherTenantAndChangesNone(): void
    {
        $this->inTenant($this->tenant, fn(): int|string => $this->insert($this->tenant));
        $attempts = [
            'insert into another tenant' => [$this->tenant, fn(): int|string => $this->insert(new Ulid())],
            'insert outside every tenant' => [null, fn(): int|string => $this->insert($this->tenant)],
            'update' => [$this->tenant, fn(): int|string => $this->connection()->update(ExecutionRecords::TABLE, ['result' => '{}'], ['tenant_id' => $this->tenant->toRfc4122()])],
            'delete' => [$this->tenant, fn(): int|string => $this->connection()->delete(ExecutionRecords::TABLE, ['tenant_id' => $this->tenant->toRfc4122()])],
        ];
        foreach ($attempts as $name => [$tenant, $attempt]) {
            try {
                $this->inTenant($tenant, $attempt);
                self::fail('The app role could ' . $name . '.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $name);
            }
        }
    }

    public function testThePurgeDeletesTheRecordsOfEveryTenantAfterThirtyDays(): void
    {
        $other = new Ulid();
        $this->inTenant($this->tenant, fn(): int|string => $this->insert($this->tenant, '-30 days -1 minute'));
        $this->inTenant($other, fn(): int|string => $this->insert($other, '-31 days'));
        $this->inTenant($other, fn(): int|string => $this->insert($other, '-30 days +1 minute'));

        $purge = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find(PurgeExecutionsCommand::NAME));
        self::assertSame(Command::SUCCESS, $purge->execute([]));

        self::assertStringStartsWith('Deleted ', $purge->getDisplay());
        self::assertSame([0, 1], [count(TenancyRows::activitiesOf($this->tenant)), count(TenancyRows::activitiesOf($other))]);
        $purge->execute([]);
        self::assertSame("Deleted 0 expired records of activities.\n", $purge->getDisplay());
    }

    private static function activity(string $run = '', string $id = '5'): ActivityInfo
    {
        $activity = new ActivityInfo();
        $activity->id = $id;
        $activity->workflowExecution = new WorkflowExecution('test/1', '' !== $run ? $run : Uuid::v4()->toRfc4122());

        return $activity;
    }

    private function insert(Ulid $tenant, string $age = 'now'): int|string
    {
        return $this->connection()->insert(ExecutionRecords::TABLE, [
            'tenant_id' => $tenant->toRfc4122(),
            'id' => new Ulid()->toRfc4122(),
            'workflow_id' => 'test/1',
            'run_id' => Uuid::v4()->toRfc4122(),
            'activity_id' => '5',
            'activity_type' => 'test.step',
            'result' => '{"metadata":{"encoding":"json/plain"},"data":true}',
            'recorded_at' => new DateTimeImmutable($age),
        ], ['recorded_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    private function visible(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM activity_execution');
        self::assertIsInt($count);

        return $count;
    }

    private function records(): ExecutionRecords
    {
        $records = self::getContainer()->get(ExecutionRecords::class);
        self::assertInstanceOf(ExecutionRecords::class, $records);

        return $records;
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenant, Closure $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
