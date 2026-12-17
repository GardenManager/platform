<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Enum\Admission;
use InvalidArgumentException;

/**
 * Which partitions the audit log has: one for each month from its oldest partition within the retention, or from the
 * current month, to $monthsAhead months after the current one, and none for a month past the retention. A month before
 * the oldest partition gets none, so a month that the retention dropped never comes back.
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
        $first = $current;
        foreach ($existing as $month) {
            if ($month->firstDay < $first->firstDay && !$this->retention->expires($month, $now)) {
                $first = $month;
            }
        }
        $last = $current->plus($this->monthsAhead);
        $create = [];
        for ($month = $first; $month->firstDay <= $last->firstDay; $month = $month->plus(1)) {
            if (!$month->isIn($existing)) {
                $create[] = $month;
            }
        }
        $drop = array_values(array_filter($existing, fn(PartitionMonth $month): bool => $this->retention->expires($month, $now)));
        usort($drop, static fn(PartitionMonth $a, PartitionMonth $b): int => $a->firstDay <=> $b->firstDay);

        return new PartitionPlan($create, $drop);
    }

    /**
     * Whether the audit log takes an entry of $month, now or once the partition job created its partition.
     *
     * @param list<PartitionMonth> $existing the months that have a partition
     */
    public function admits(PartitionMonth $month, array $existing, DateTimeImmutable $now): Admission
    {
        if ($this->retention->expires($month, $now)) {
            return Admission::Never;
        }
        if ($month->isIn($existing)) {
            return Admission::Now;
        }

        return $month->isIn($this->plan($existing, $now)->create) ? Admission::Later : Admission::Never;
    }
}
