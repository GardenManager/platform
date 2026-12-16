<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Which partitions the audit log has: one for the current month and each of the next $monthsAhead months, and none for
 * a month past the retention.
 */
final readonly class PartitionPolicy
{
    /**
     * Each month ahead is a partition that every read of the audit log without a time range plans.
     */
    public const int MAX_MONTHS_AHEAD = 24;

    public function __construct(
        public int $monthsAhead,
        public PartitionRetention $retention,
    ) {
        if ($monthsAhead < 1 || $monthsAhead > self::MAX_MONTHS_AHEAD) {
            throw new InvalidArgumentException(sprintf('The audit log has partitions 1 to %d months ahead, not %d.', self::MAX_MONTHS_AHEAD, $monthsAhead));
        }
    }

    /**
     * @param list<PartitionMonth> $existing the months that have a partition
     */
    public function plan(array $existing, DateTimeImmutable $now): PartitionPlan
    {
        $current = PartitionMonth::of($now);
        $create = [];
        for ($ahead = 0; $ahead <= $this->monthsAhead; ++$ahead) {
            $month = $current->plus($ahead);
            if (!$month->isIn($existing)) {
                $create[] = $month;
            }
        }
        $drop = array_values(array_filter($existing, fn(PartitionMonth $month): bool => $this->retention->expires($month, $now)));
        usort($drop, static fn(PartitionMonth $a, PartitionMonth $b): int => $a->firstDay <=> $b->firstDay);

        return new PartitionPlan($create, $drop);
    }
}
