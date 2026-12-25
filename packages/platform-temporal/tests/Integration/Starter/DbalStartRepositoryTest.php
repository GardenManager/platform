<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Integration\Starter;

use DateTimeImmutable;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Temporal\Starter\DbalStartRepository;
use GardenManager\Platform\Temporal\Starter\PendingStart;
use GardenManager\Platform\Temporal\Tests\Fixture\StartTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(DbalStartRepository::class)]
final class DbalStartRepositoryTest extends TestCase
{
    private SystemConnection $system;
    private DbalStartRepository $starts;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        StartTable::create();
        $this->system = StartTable::system();
        $this->starts = new DbalStartRepository($this->system);
        $this->now = new DateTimeImmutable('2026-12-25 10:00:00+00:00');
    }

    protected function tearDown(): void
    {
        $this->system->close();
        StartTable::drop();
    }

    public function testItReadsTheStartsOfEveryTenantInTheOrderTheyWereWritten(): void
    {
        StartTable::write($this->system, 'provisioning/a', $this->now, ['01MAP3JAMFH5BFRS1CY3KEY89T', '0c275d7d-a690-5c05-880a-e5cb7243c36e']);
        StartTable::write($this->system, 'provisioning/b', $this->now);
        StartTable::write($this->system, 'provisioning/c', $this->now);

        $due = $this->starts->due($this->now, 2);

        self::assertSame(['provisioning/a', 'provisioning/b'], self::ids($due));
        $first = $due[0] ?? null;
        self::assertNotNull($first);
        self::assertSame(['provisioning', 'identity', StartTable::TRACEPARENT, 0], [$first->workflowType, $first->taskQueue, $first->traceparent, $first->refusals]);
        self::assertTrue(Ulid::isValid($first->tenantId, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32));
        self::assertSame(strtoupper($first->tenantId), $first->tenantId);
        self::assertSame(['01MAP3JAMFH5BFRS1CY3KEY89T', '0c275d7d-a690-5c05-880a-e5cb7243c36e'], $first->input);
    }

    public function testAPostponedStartIsDueAgainAtItsTimeWithItsRefusals(): void
    {
        StartTable::write($this->system, 'provisioning/a', $this->now);
        StartTable::write($this->system, 'provisioning/b', $this->now);
        [$refused] = $this->starts->due($this->now, 1) + [null];
        self::assertNotNull($refused);

        $this->starts->postpone($refused, $this->now->modify('+2 seconds'), 'INVALID_ARGUMENT');

        self::assertSame(['provisioning/b'], self::ids($this->starts->due($this->now->modify('+1 second'), 10)));
        $due = $this->starts->due($this->now->modify('+2 seconds'), 10);
        self::assertSame(['provisioning/a', 'provisioning/b'], self::ids($due));
        self::assertSame(1, ($due[0] ?? null)?->refusals);
        self::assertSame('INVALID_ARGUMENT', $this->system->fetchOne("SELECT last_refusal FROM workflow_start WHERE workflow_id = 'provisioning/a'"));
    }

    public function testAPostponedStartNeverWaitsShorterThanAsked(): void
    {
        StartTable::write($this->system, 'provisioning/a', $this->now);
        $start = $this->starts->due($this->now, 1)[0] ?? null;
        self::assertNotNull($start);

        $this->starts->postpone($start, $this->now->modify('+1950 milliseconds'), 'NOT_FOUND');

        self::assertSame([], $this->starts->due($this->now->modify('+1940 milliseconds'), 1));
        self::assertCount(1, $this->starts->due($this->now->modify('+2 seconds'), 1));
    }

    public function testAConfirmedStartIsGoneAndTheBacklogCountsTheOthersThePostponedIncluded(): void
    {
        self::assertSame([0, null], [$this->starts->backlog()->count, $this->starts->backlog()->oldest]);
        StartTable::write($this->system, 'provisioning/a', $this->now);
        StartTable::write($this->system, 'provisioning/b', $this->now->modify('+5 seconds'));
        StartTable::write($this->system, 'provisioning/c', $this->now->modify('+9 seconds'));
        $due = $this->starts->due($this->now->modify('+9 seconds'), 10);
        self::assertCount(3, $due);

        $this->starts->confirm($due[0]);
        $this->starts->postpone($due[1], $this->now->modify('+1 hour'), 'NOT_FOUND');

        $backlog = $this->starts->backlog();
        self::assertSame(2, $backlog->count);
        self::assertSame(15.0, $backlog->lag($this->now->modify('+20 seconds')));
        self::assertSame(['provisioning/c'], self::ids($this->starts->due($this->now->modify('+9 seconds'), 10)));
    }

    /**
     * @param list<PendingStart> $starts
     *
     * @return list<string>
     */
    private static function ids(array $starts): array
    {
        return array_map(static fn(PendingStart $start): string => $start->workflowId, $starts);
    }
}
