<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * Whether the audit log takes an entry of a month.
 */
enum Admission
{
    /** The month has a partition within the retention. */
    case Now;
    /** The partition job creates the partition of the month on its next run. */
    case Later;
    /** The month is past the retention, before the oldest partition, or beyond the months ahead. */
    case Never;
}
