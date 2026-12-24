<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * The monthly partitions of the audit logs and the record of their changes. Only the owner of the logs may change them.
 */
#[TenantLess(reason: 'The partitions hold the entries of every tenant and belong to the cell, as the record of their changes does.')]
interface AuditPartitionRepository
{
    /**
     * Whether the role of the connection owns both audit logs and so may change their partitions.
     */
    public function mayChangePartitions(): bool;

    /**
     * The months that have a partition of the log, in their order.
     *
     * @return list<PartitionMonth>
     */
    public function months(PartitionedLog $log): array;

    /**
     * Waits until no other run of the partition job changes the partitions, and lets this transaction wait for a lock
     * only briefly, so that the reads and inserts of the audit log are never held up for long.
     */
    public function lockPartitions(): void;

    /**
     * Creates the partition of the month with the row-level security, the policy and the grants of the log.
     */
    public function create(PartitionedLog $log, PartitionMonth $month): void;

    /**
     * Drops the partition of the month of the log and every entry in it.
     */
    public function drop(PartitionedLog $log, PartitionMonth $month): void;

    public function record(AuditPartitionChange $change): void;
}
