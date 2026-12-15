<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;

/**
 * The audit log of the tenants: entries are appended, and none changes once recorded.
 */
interface AuditEntryRepository
{
    public function add(AuditEntry $entry): void;
}
