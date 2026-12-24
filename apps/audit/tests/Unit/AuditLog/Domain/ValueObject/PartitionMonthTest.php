<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartitionMonth::class)]
final class PartitionMonthTest extends TestCase
{
    #[TestWith(['2026-12-16T10:00:00Z', 'audit_entry_2026_12', '2026-12-01T00:00:00+00:00'])]
    #[TestWith(['2026-12-31T23:59:59Z', 'audit_entry_2026_12', '2026-12-01T00:00:00+00:00'])]
    #[TestWith(['2027-01-01T13:59:59+14:00', 'audit_entry_2026_12', '2026-12-01T00:00:00+00:00'])]
    #[TestWith(['2027-01-01T00:00:00Z', 'audit_entry_2027_01', '2027-01-01T00:00:00+00:00'])]
    public function testTheMonthOfAnInstantIsItsMonthInUtc(string $instant, string $partition, string $firstDay): void
    {
        $month = PartitionMonth::of(new DateTimeImmutable($instant));

        self::assertSame($partition, $month->partitionName(PartitionedLog::Tenants));
        self::assertSame($firstDay, $month->firstDay->format(DATE_ATOM));
    }

    public function testAMonthEndsWhereTheNextBegins(): void
    {
        $february = PartitionMonth::of(new DateTimeImmutable('2028-02-29T12:00:00Z'));

        self::assertSame('2028-03-01T00:00:00+00:00', $february->end()->format(DATE_ATOM));
        self::assertTrue($february->plus(1)->equals(PartitionMonth::of($february->end())));
    }

    #[TestWith([1, 'audit_entry_2027_01'])]
    #[TestWith([13, 'audit_entry_2028_01'])]
    #[TestWith([-12, 'audit_entry_2025_12'])]
    #[TestWith([0, 'audit_entry_2026_12'])]
    public function testMonthsAreCountedAcrossYears(int $months, string $partition): void
    {
        self::assertSame($partition, PartitionMonth::of(new DateTimeImmutable('2026-12-31T23:00:00Z'))->plus($months)->partitionName(PartitionedLog::Tenants));
    }

    public function testAPartitionNameGivesItsMonth(): void
    {
        $month = PartitionMonth::fromPartitionName(PartitionedLog::Tenants, 'audit_entry_2099_03');

        self::assertNotNull($month);
        self::assertSame('2099-03-01T00:00:00+00:00', $month->firstDay->format(DATE_ATOM));
        self::assertSame('audit_entry_2099_03', $month->partitionName(PartitionedLog::Tenants));
    }

    #[TestWith(['audit_entry_2099_13'])]
    #[TestWith(['audit_entry_2099_00'])]
    #[TestWith(['audit_entry_2099_3'])]
    #[TestWith(['audit_entry_2099_03_old'])]
    #[TestWith(["audit_entry_2099_03\n"])]
    #[TestWith(['audit_entry_default'])]
    #[TestWith(['outbox'])]
    public function testANameOfAnotherFormHasNoMonth(string $name): void
    {
        self::assertNull(PartitionMonth::fromPartitionName(PartitionedLog::Tenants, $name));
    }

    public function testEachLogNamesItsPartitionsAfterItsTable(): void
    {
        $month = PartitionMonth::fromPartitionName(PartitionedLog::Cell, 'cell_audit_entry_2099_03');

        self::assertNotNull($month);
        self::assertSame(['cell_audit_entry_2099_03', 'audit_entry_2099_03'], [$month->partitionName(PartitionedLog::Cell), $month->partitionName(PartitionedLog::Tenants)]);
        self::assertNull(PartitionMonth::fromPartitionName(PartitionedLog::Tenants, 'cell_audit_entry_2099_03'));
        self::assertNull(PartitionMonth::fromPartitionName(PartitionedLog::Cell, 'audit_entry_2099_03'));
    }

    public function testAMonthIsInAListThatHoldsTheSameMonth(): void
    {
        $month = PartitionMonth::of(new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertTrue($month->isIn([$month->plus(1), PartitionMonth::of(new DateTimeImmutable('2026-12-01T00:00:00Z'))]));
        self::assertFalse($month->isIn([$month->plus(1), $month->plus(-1)]));
        self::assertFalse($month->isIn([]));
    }
}
