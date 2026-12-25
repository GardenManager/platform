<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Applies the rule for the audit log of a tenant that is being deleted, inside the tenant: every entry stays until the
 * retention drops its month, also one that arrives later, and only the operator of the cell reads them from now on.
 */
#[NoPermissionRequired(reason: 'A step of the deletion of the tenant, which identity was allowed to ask for.')]
final readonly class CloseAuditLogCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
