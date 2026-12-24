<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\Dto\AuditPage;
use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the audit log of the tenant, newest first.
 *
 * @implements Query<AuditEntriesView>
 */
#[RequiresPermission('can_view_audit_log')]
final readonly class ListAuditEntriesQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public AuditPage $page = new AuditPage(),
    ) {}
}
