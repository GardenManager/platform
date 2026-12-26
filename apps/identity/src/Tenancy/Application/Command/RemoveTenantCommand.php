<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Removes the row of a tenant that is being deleted, inside the tenant, and tells other services.
 */
#[NoPermissionRequired(reason: 'A step of the deletion of the tenant, which the command that asked for it was allowed to.')]
final readonly class RemoveTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $run,
    ) {}
}
