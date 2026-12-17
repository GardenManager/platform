<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use Symfony\Component\Uid\Ulid;

/**
 * The audit log of the tenants: entries are appended, and none changes once recorded.
 */
interface AuditEntryRepository
{
    /**
     * Appends the entry; false when the log holds the entry of its source event already, which it leaves as it is.
     */
    public function add(AuditEntry $entry): bool;

    /**
     * At most $limit entries of the tenant that match the filter, newest first: from the newest on, or those older than
     * $position.
     *
     * @return list<AuditEntry>
     */
    public function newestOlderThan(Ulid $tenantId, AuditEntryFilter $filter, ?AuditEntryPosition $position, int $limit): array;

    /**
     * At most $limit entries of the tenant that match the filter and are newer than $position, oldest first.
     *
     * @return list<AuditEntry>
     */
    public function oldestNewerThan(Ulid $tenantId, AuditEntryFilter $filter, AuditEntryPosition $position, int $limit): array;
}
