<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Makes the founder of a provisioning tenant its owner, inside the tenant.
 */
#[NoPermissionRequired(reason: 'A step of the provisioning of the tenant, which the command that created the tenant was allowed to ask for.')]
final readonly class CreateTenantOwnerCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $run,
    ) {}
}
