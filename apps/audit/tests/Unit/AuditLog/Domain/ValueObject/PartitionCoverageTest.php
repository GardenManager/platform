<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionCoverage;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartitionCoverage::class)]
final class PartitionCoverageTest extends TestCase
{
    /**
     * @param list<string> $suffixes
     */
    #[TestWith([['2026_12', '2027_01', '2027_02', '2027_03'], 3, '2027_03'])]
    #[TestWith([['2026_12'], 0, '2026_12'])]
    #[TestWith([['2026_12', '2027_02', '2027_03'], 0, '2027_03'])]
    #[TestWith([['2027_01', '2027_02'], 2, '2027_02'])]
    #[TestWith([['2026_11', '2026_12', '2027_01', '2027_03'], 1, '2027_03'])]
    public function testTheMonthsAheadEndAtTheFirstGap(array $suffixes, int $ahead, string $newest): void
    {
        $months = array_map(static fn(string $suffix): PartitionMonth => PartitionMonth::fromPartitionName('audit_entry_' . $suffix) ?? self::fail(), array_reverse($suffixes));

        $coverage = PartitionCoverage::of($months, new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame($ahead, $coverage->monthsAhead);
        self::assertSame('audit_entry_' . $newest, $coverage->newest?->partitionName());
    }

    public function testWithoutAPartitionNothingIsAhead(): void
    {
        $coverage = PartitionCoverage::of([], new DateTimeImmutable('2026-12-16T10:00:00Z'));

        self::assertSame(0, $coverage->monthsAhead);
        self::assertNull($coverage->newest);
    }
}
