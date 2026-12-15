<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Relay;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Messaging\Relay\DbalOutboxRepository;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use GardenManager\Platform\Persistence\System\SystemConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(DbalOutboxRepository::class)]
final class DbalOutboxRepositoryTest extends TestCase
{
    private Connection $app;
    private Connection $other;
    private SystemConnection $system;
    private DbalOutboxRepository $outbox;

    protected function setUp(): void
    {
        OutboxTable::create();
        $this->app = OutboxTable::app();
        $this->other = OutboxTable::app();
        $this->system = OutboxTable::system();
        $this->outbox = new DbalOutboxRepository($this->system);
    }

    protected function tearDown(): void
    {
        foreach ([$this->app, $this->other] as $connection) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
        $this->system->close();
    }

    public function testTheSystemRoleReadsThePendingEventsOfEveryTenantInTheOrderTheyWereWritten(): void
    {
        $first = new Ulid();
        $second = new Ulid();
        $aggregate = new Ulid();
        $ids = [
            OutboxTable::write($this->app, $second, $aggregate, 1),
            OutboxTable::write($this->app, $first, new Ulid(), 1),
            OutboxTable::write($this->app, $second, $aggregate, 2),
        ];

        $pending = $this->outbox->pending(10);

        self::assertSame(array_map(static fn(Ulid $id): string => $id->toRfc4122(), $ids), self::ids($pending));
        self::assertSame([self::at($pending, 0)->position + 1, self::at($pending, 0)->position + 2], [self::at($pending, 1)->position, self::at($pending, 2)->position]);
        self::assertSame(OutboxTable::TOPIC, self::at($pending, 0)->topic);
        self::assertSame($aggregate->toRfc4122(), self::at($pending, 0)->key);
        self::assertSame(OutboxTable::TRACEPARENT, self::at($pending, 0)->traceparent);
        $event = json_decode(self::at($pending, 0)->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertSame($ids[0]->toBase32(), $event['id'] ?? null);
        self::assertCount(2, $this->outbox->pending(2));
    }

    public function testAnEventWhoseTransactionCommitsLaterThanAHigherPositionIsStillRead(): void
    {
        $tenant = new Ulid();
        OutboxTable::begin($this->app, $tenant);
        $late = OutboxTable::insert($this->app, $tenant, new Ulid(), 1);
        $early = OutboxTable::write($this->other, $tenant, new Ulid(), 1);

        $first = $this->outbox->pending(10);
        self::assertSame([$early->toRfc4122()], self::ids($first));
        $this->outbox->markPublished([self::at($first, 0)->position]);
        $this->outbox->deletePublished();
        $this->app->commit();

        $second = $this->outbox->pending(10);
        self::assertSame([$late->toRfc4122()], self::ids($second));
        self::assertLessThan(self::at($first, 0)->position, self::at($second, 0)->position);
    }

    public function testOnlyMarkedEventsAreDeletedAndTheBacklogCountsTheOthers(): void
    {
        $tenant = new Ulid();
        $old = new DateTimeImmutable('-90 seconds');
        OutboxTable::write($this->app, $tenant, new Ulid(), 1, $old);
        OutboxTable::write($this->app, $tenant, new Ulid(), 1, new DateTimeImmutable('-30 seconds'));
        OutboxTable::write($this->app, new Ulid(), new Ulid(), 1, new DateTimeImmutable('-10 seconds'));
        $pending = $this->outbox->pending(10);

        $this->outbox->markPublished([self::at($pending, 0)->position, self::at($pending, 2)->position]);
        $marked = $this->outbox->backlog();
        $deleted = $this->outbox->deletePublished();

        self::assertSame(1, $marked->count);
        self::assertSame(2, $deleted);
        self::assertSame([self::at($pending, 1)->id], self::ids($this->outbox->pending(10)));
        $lag = $this->outbox->backlog()->lag(new DateTimeImmutable());
        self::assertGreaterThanOrEqual(30.0, $lag);
        self::assertLessThan(60.0, $lag);
        $this->outbox->markPublished([self::at($pending, 1)->position]);
        $this->outbox->deletePublished();
        $empty = $this->outbox->backlog();
        self::assertSame(0, $empty->count);
        self::assertNull($empty->oldest);
    }

    public function testTheOutboxRefusesASecondEventOfTheSameAggregateVersion(): void
    {
        $tenant = new Ulid();
        $aggregate = new Ulid();
        OutboxTable::write($this->app, $tenant, $aggregate, 1);
        OutboxTable::write($this->app, new Ulid(), $aggregate, 1);

        $this->expectException(UniqueConstraintViolationException::class);

        OutboxTable::write($this->app, $tenant, $aggregate, 1);
    }

    public function testTheAppRoleCannotChooseAPosition(): void
    {
        $tenant = new Ulid();
        OutboxTable::begin($this->app, $tenant);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageIsOrContains('cannot insert a non-DEFAULT value into column "position"');

        $this->app->executeStatement(
            "INSERT INTO outbox (tenant_id, id, position, aggregatetype, aggregateid, aggregate_version, type, topic, payload, traceparent, created_at) VALUES (?, ?, 1, 'sample', ?, 1, 'audit.sample.recorded.v1', 'audit.events.v1', '{}', '-', now())",
            [$tenant->toRfc4122(), new Ulid()->toRfc4122(), new Ulid()->toRfc4122()],
        );
    }

    /**
     * @param list<PendingEvent> $events
     *
     * @return list<string>
     */
    private static function ids(array $events): array
    {
        return array_map(static fn(PendingEvent $event): string => $event->id, $events);
    }

    /**
     * @param list<PendingEvent> $events
     */
    private static function at(array $events, int $index): PendingEvent
    {
        return $events[$index] ?? self::fail(sprintf('No pending event at index %d.', $index));
    }
}
