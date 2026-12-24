<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Enum\Admission;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionPlan;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionPolicy;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionRetention;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartitionPolicy::class)]
#[CoversClass(PartitionRetention::class)]
#[CoversClass(PartitionPlan::class)]
final class PartitionPolicyTest extends TestCase
{
    public function testTheCurrentMonthAndTheMonthsAheadThatHaveNoPartitionAreCreated(): void
    {
        $plan = new PartitionPolicy(3, new PartitionRetention(12))->plan(self::months('2026_12'), new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame(['audit_entry_2027_01', 'audit_entry_2027_02', 'audit_entry_2027_03'], self::names($plan->create));
        self::assertSame([], $plan->drop);
    }

    public function testAGapIsFilledAndTheMissingCurrentMonthCreated(): void
    {
        $plan = new PartitionPolicy(3, new PartitionRetention(12))->plan(self::months('2027_01', '2027_03'), new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame(['audit_entry_2026_12', 'audit_entry_2027_02'], self::names($plan->create));
    }

    public function testNothingChangesWhenEveryPartitionIsInPlace(): void
    {
        $plan = new PartitionPolicy(2, new PartitionRetention(12))->plan(self::months('2026_10', '2026_11', '2026_12', '2027_01', '2027_02', '2027_06'), new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertTrue($plan->isEmpty());
    }

    public function testAMissingMonthSinceTheOldestPartitionWithinTheRetentionIsCreated(): void
    {
        $plan = new PartitionPolicy(2, new PartitionRetention(12))->plan(self::months('2026_06', '2026_09', '2026_12'), new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame(['audit_entry_2026_07', 'audit_entry_2026_08', 'audit_entry_2026_10', 'audit_entry_2026_11', 'audit_entry_2027_01', 'audit_entry_2027_02'], self::names($plan->create));
    }

    public function testNoMonthBeforeTheOldestPartitionWithinTheRetentionIsCreated(): void
    {
        $plan = new PartitionPolicy(1, new PartitionRetention(12))->plan(self::months('2025_01', '2026_10'), new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame(['audit_entry_2026_11', 'audit_entry_2026_12', 'audit_entry_2027_01'], self::names($plan->create));
        self::assertSame(['audit_entry_2025_01'], self::names($plan->drop));
    }

    #[TestWith(['2026_12', Admission::Now])]
    #[TestWith(['2026_06', Admission::Now])]
    #[TestWith(['2026_07', Admission::Later])]
    #[TestWith(['2027_02', Admission::Later])]
    #[TestWith(['2027_03', Admission::Never])]
    #[TestWith(['2026_05', Admission::Never])]
    #[TestWith(['2025_01', Admission::Never])]
    #[TestWith(['2025_12', Admission::Never])]
    public function testAnEntryOfAMonthIsTakenWhileItsPartitionIsWithinTheRetentionOrOnceTheJobCreatedIt(string $month, Admission $admission): void
    {
        $existing = self::months('2025_01', '2026_06', '2026_12');

        $of = PartitionMonth::fromPartitionName(PartitionedLog::Tenants, 'audit_entry_' . $month) ?? self::fail('No month: ' . $month);

        self::assertSame($admission, new PartitionPolicy(2, new PartitionRetention(12))->admits($of, $existing, new DateTimeImmutable('2026-12-16T10:00:00Z')));
    }

    public function testExactlyTheMonthsWhoseEveryEntryIsOlderThanTheRetentionAreDropped(): void
    {
        $existing = self::months('2099_04', '2099_05', '2099_06', '2099_07', '2100_06');

        $atTheEndOfMay = new PartitionPolicy(1, new PartitionRetention(12))->plan($existing, new DateTimeImmutable('2100-05-31T23:59:59Z'));
        $atTheStartOfJune = new PartitionPolicy(1, new PartitionRetention(12))->plan(array_reverse($existing), new DateTimeImmutable('2100-06-01T00:00:00Z'));

        self::assertSame(['audit_entry_2099_04'], self::names($atTheEndOfMay->drop));
        self::assertSame(['audit_entry_2099_04', 'audit_entry_2099_05'], self::names($atTheStartOfJune->drop));
    }

    /**
     * @param list<string> $dropped
     */
    #[TestWith(['2100-03-31T12:00:00Z', 1, ['audit_entry_2100_01']])]
    #[TestWith(['2100-03-01T00:00:00Z', 1, ['audit_entry_2100_01']])]
    #[TestWith(['2100-02-28T23:59:59Z', 1, []])]
    #[TestWith(['2100-03-31T12:00:00Z', 2, []])]
    public function testARetentionCountsWholeMonths(string $now, int $months, array $dropped): void
    {
        $plan = new PartitionPolicy(1, new PartitionRetention($months))->plan(self::months('2100_01', '2100_02', '2100_03', '2100_04'), new DateTimeImmutable($now));

        self::assertSame($dropped, self::names($plan->drop));
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testARetentionOfLessThanAMonthIsRefused(int $months): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('at least 1 month');
        new PartitionRetention($months);
    }

    #[TestWith([0])]
    #[TestWith([-3])]
    #[TestWith([25])]
    public function testMonthsAheadOutsideOneTo24AreRefused(int $months): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('1 to 24 months ahead');
        new PartitionPolicy($months, new PartitionRetention(12));
    }

    public function testUpTo24MonthsAheadAreCreated(): void
    {
        $plan = new PartitionPolicy(24, new PartitionRetention(12))->plan([], new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertCount(25, $plan->create);
        self::assertSame('audit_entry_2028_12', $plan->create[24]->partitionName(PartitionedLog::Tenants));
    }

    /**
     * @return list<PartitionMonth>
     */
    private static function months(string ...$suffixes): array
    {
        return array_map(static fn(string $suffix): PartitionMonth => PartitionMonth::fromPartitionName(PartitionedLog::Tenants, 'audit_entry_' . $suffix) ?? self::fail('No month: ' . $suffix), array_values($suffixes));
    }

    /**
     * @param list<PartitionMonth> $months
     *
     * @return list<string>
     */
    private static function names(array $months): array
    {
        return array_map(static fn(PartitionMonth $month): string => $month->partitionName(PartitionedLog::Tenants), $months);
    }
}
