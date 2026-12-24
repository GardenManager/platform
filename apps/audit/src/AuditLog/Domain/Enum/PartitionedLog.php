<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * The two audit logs, by their partitioned table: that of the tenants, and that of the cell, whose entries belong to no
 * tenant.
 */
enum PartitionedLog: string
{
    case Tenants = 'audit_entry';
    case Cell = 'cell_audit_entry';
}
