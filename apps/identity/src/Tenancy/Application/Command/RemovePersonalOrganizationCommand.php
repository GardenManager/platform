<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Removes the organization of a tenant that was deleted when it is a personal one without another tenant, outside every
 * tenant, so that its user can sign up again. A repetition finds nothing to remove.
 */
#[NoPermissionRequired(reason: 'A step of the deletion of the tenant, which the command that asked for it was allowed to.')]
final readonly class RemovePersonalOrganizationCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $organizationId,
    ) {}
}
