<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * How many months the audit log keeps an entry: a month expires once every entry of it is that much older.
 */
final readonly class PartitionRetention
{
    public function __construct(
        public int $months,
    ) {
        if ($months < 1) {
            throw new InvalidArgumentException(sprintf('The retention of the audit log is at least 1 month, not %d.', $months));
        }
    }

    public function expires(PartitionMonth $month, DateTimeImmutable $now): bool
    {
        return $month->end()->modify(sprintf('+%d months', $this->months)) <= $now;
    }
}
