<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;

/**
 * How far the partitions of the audit log reach: the months after the current one that have a partition without a gap,
 * and the newest month that has one.
 */
final readonly class PartitionCoverage
{
    private function __construct(
        public int $monthsAhead,
        public ?PartitionMonth $newest,
    ) {}

    /**
     * @param list<PartitionMonth> $existing the months that have a partition
     */
    public static function of(array $existing, DateTimeImmutable $now): self
    {
        $ahead = 0;
        $current = PartitionMonth::of($now);
        while ($current->plus($ahead + 1)->isIn($existing)) {
            ++$ahead;
        }
        $newest = null;
        foreach ($existing as $month) {
            if (null === $newest || $month->firstDay > $newest->firstDay) {
                $newest = $month;
            }
        }

        return new self($ahead, $newest);
    }

    /**
     * The coverage that every one of the logs reaches.
     */
    public static function ofAll(self $coverage, self ...$others): self
    {
        foreach ($others as $other) {
            $newest = null === $coverage->newest || null === $other->newest ? null : ($other->newest->firstDay < $coverage->newest->firstDay ? $other->newest : $coverage->newest);
            $coverage = new self(min($coverage->monthsAhead, $other->monthsAhead), $newest);
        }

        return $coverage;
    }
}
