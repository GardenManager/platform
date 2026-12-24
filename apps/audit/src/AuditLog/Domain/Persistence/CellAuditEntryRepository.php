<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\CellAuditEntry;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * The audit log of the cell, which shows only outside every tenant: entries are appended, and none changes once
 * recorded.
 */
#[TenantLess(reason: 'The entries of the cell belong to no tenant.')]
interface CellAuditEntryRepository
{
    /**
     * Appends the entry; false when the log holds the entry of its source event already, which it leaves as it is.
     */
    public function add(CellAuditEntry $entry): bool;

    /**
     * At most $limit entries that match the filter, newest first: from the newest on, or those older than $position.
     *
     * @return list<CellAuditEntry>
     */
    public function newestOlderThan(AuditEntryFilter $filter, ?AuditEntryPosition $position, int $limit): array;

    /**
     * At most $limit entries that match the filter and are newer than $position, oldest first.
     *
     * @return list<CellAuditEntry>
     */
    public function oldestNewerThan(AuditEntryFilter $filter, AuditEntryPosition $position, int $limit): array;
}
