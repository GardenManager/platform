<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\Dto\AuditPage;
use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A page of the audit log of a tenant that was deleted, newest first, for the operator of the cell, by its namespace. It
 * runs inside the tenant.
 *
 * @implements Query<AuditEntriesView>
 */
#[RequiresPermission('can_view_audit_log', object: 'cell')]
final readonly class ListDeletedTenantAuditEntriesQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
        public Ulid $tenantId,
        public AuditPage $page = new AuditPage(),
    ) {}
}
