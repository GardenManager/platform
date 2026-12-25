<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Gives a tenant whose deletion failed before the point of no return its status and its access back, inside the tenant.
 */
#[NoPermissionRequired(reason: 'A step of the deletion of the tenant, which the command that asked for it was allowed to.')]
final readonly class CancelTenantDeletionCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $run,
    ) {}
}
