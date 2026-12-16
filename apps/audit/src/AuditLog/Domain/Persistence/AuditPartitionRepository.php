<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * The monthly partitions of the audit log and the record of their changes. Only the owner of the audit log may change
 * them.
 */
#[TenantLess(reason: 'The partitions hold the entries of every tenant and belong to the cell, as the record of their changes does.')]
interface AuditPartitionRepository
{
    /**
     * Whether the role of the connection owns the audit log and so may change its partitions.
     */
    public function mayChangePartitions(): bool;

    /**
     * The months that have a partition, in their order.
     *
     * @return list<PartitionMonth>
     */
    public function months(): array;

    /**
     * Waits until no other run of the partition job changes the partitions, and lets this transaction wait for a lock
     * only briefly, so that the reads and inserts of the audit log are never held up for long.
     */
    public function lockPartitions(): void;

    /**
     * Creates the partition of the month with the row-level security, the policy and the grants of the audit log.
     */
    public function create(PartitionMonth $month): void;

    /**
     * Drops the partition of the month and every entry in it.
     */
    public function drop(PartitionMonth $month): void;

    public function record(AuditPartitionChange $change): void;
}
