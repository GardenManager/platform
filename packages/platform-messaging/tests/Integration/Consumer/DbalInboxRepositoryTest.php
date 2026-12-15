<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Consumer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Platform\Messaging\Consumer\DbalInboxRepository;
use GardenManager\Platform\Messaging\Consumer\DbalInboxRetentionRepository;
use GardenManager\Platform\Messaging\Tests\Fixture\InboxTables;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use GardenManager\Platform\Persistence\System\SystemConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;

#[CoversClass(DbalInboxRepository::class)]
#[CoversClass(DbalInboxRetentionRepository::class)]
final class DbalInboxRepositoryTest extends TestCase
{
    private const string TYPE = 'audit.sample.recorded.v1';
    private const string CELL_TYPE = 'identity.organization.created.v1';

    private MockClock $clock;
    private Connection $app;
    private SystemConnection $system;
    private DbalInboxRepository $inbox;

    protected function setUp(): void
    {
        InboxTables::create();
        $this->clock = new MockClock('2026-12-15 10:00:00');
        $this->app = OutboxTable::app();
        $this->system = OutboxTable::system();
        $this->inbox = new DbalInboxRepository($this->app, $this->clock);
    }

    protected function tearDown(): void
    {
        if ($this->app->isTransactionActive()) {
            $this->app->rollBack();
        }
        $this->app->close();
        $this->system->close();
    }

    public function testAnEventIsClaimedOnceInTheTransactionOfItsTenant(): void
    {
        $tenant = new Ulid();
        $id = new Ulid();
        OutboxTable::begin($this->app, $tenant);

        self::assertTrue($this->inbox->claim($tenant, $id, self::TYPE));
        self::assertFalse($this->inbox->claim($tenant, $id, self::TYPE));
        self::assertTrue($this->app->isTransactionActive());
        $this->app->commit();

        self::assertSame([[$tenant->toRfc4122(), $id->toRfc4122(), self::TYPE, '2026-12-15 10:00:00+00']], $this->rows());
    }

    public function testAClaimRollsBackWithItsTransaction(): void
    {
        $tenant = new Ulid();
        OutboxTable::begin($this->app, $tenant);
        $this->inbox->claim($tenant, new Ulid(), self::TYPE);
        $this->app->rollBack();

        self::assertSame([], $this->rows());
    }

    public function testTheTransactionOfAnotherTenantCannotClaimTheEvent(): void
    {
        OutboxTable::begin($this->app, new Ulid());
        try {
            $this->inbox->claim(new Ulid(), new Ulid(), self::TYPE);
            self::fail('The inbox took an event of another tenant.');
        } catch (DriverException $exception) {
            self::assertSame('42501', $exception->getSQLState());
        }
    }

    public function testAFactOfTheCellIsClaimedOnceWithoutATenantAndOnlyOutsideEveryTenant(): void
    {
        $id = new Ulid();
        OutboxTable::begin($this->app, null);

        self::assertTrue($this->inbox->claimTenantLess($id, self::CELL_TYPE));
        self::assertFalse($this->inbox->claimTenantLess($id, self::CELL_TYPE));
        $this->app->commit();

        self::assertSame([[null, $id->toRfc4122(), self::CELL_TYPE, '2026-12-15 10:00:00+00']], $this->rows());
        OutboxTable::begin($this->app, new Ulid());
        self::assertSame([], $this->app->fetchAllNumeric('SELECT id FROM inbox'));
        $this->app->rollBack();
        OutboxTable::begin($this->app, null);
        self::assertSame([[$id->toRfc4122()]], $this->app->fetchAllNumeric('SELECT id FROM inbox'));
    }

    public function testATenantTransactionCannotClaimAFactOfTheCellNorTheCellAnEventOfATenant(): void
    {
        foreach ([
            'a tenant claims a fact of the cell' => [new Ulid(), fn(): bool => $this->inbox->claimTenantLess(new Ulid(), self::CELL_TYPE)],
            'the cell claims an event of a tenant' => [null, fn(): bool => $this->inbox->claim(new Ulid(), new Ulid(), self::TYPE)],
        ] as $case => [$tenant, $claim]) {
            OutboxTable::begin($this->app, $tenant);
            try {
                $claim();
                self::fail('The inbox let ' . $case . '.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $case);
            } finally {
                $this->app->rollBack();
            }
        }
        self::assertSame([], $this->rows());
    }

    public function testTheRetentionDeletesTheOldestRowsOfEveryTenantAndOfNoneABatchAtATime(): void
    {
        $now = $this->clock->now();
        $expired = [];
        foreach (['-40 days', '-35 days', '-31 days', '-1 day'] as $index => $age) {
            $tenant = 1 === $index ? null : new Ulid();
            $id = new Ulid();
            $this->clock->modify($now->modify($age)->format(DATE_RFC3339));
            OutboxTable::begin($this->app, $tenant);
            null === $tenant ? $this->inbox->claimTenantLess($id, self::CELL_TYPE) : $this->inbox->claim($tenant, $id, self::TYPE);
            $this->app->commit();
            if ($index < 3) {
                $expired[] = $id->toRfc4122();
            }
        }
        $retention = new DbalInboxRetentionRepository($this->system);
        $before = $now->modify('-30 days');

        self::assertSame(2, $retention->prune($before, 2));
        self::assertSame([$expired[2]], array_values(array_filter($expired, fn(string $id): bool => in_array($id, array_column($this->rows(), 1), true))));
        self::assertSame(1, $retention->prune($before, 2));
        self::assertSame(0, $retention->prune($before, 2));
        self::assertCount(1, $this->rows());
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(): array
    {
        return $this->system->createQueryBuilder()
            ->select('tenant_id', 'id', 'type', "to_char(processed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') || '+00'")
            ->from('inbox')
            ->orderBy('processed_at')
            ->executeQuery()
            ->fetchAllNumeric();
    }
}
