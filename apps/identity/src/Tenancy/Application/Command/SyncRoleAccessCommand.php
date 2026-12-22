<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Makes the authorization tuples of the role what its row grants, inside its tenant.
 */
#[NoPermissionRequired(reason: 'The projector and the reconcile of identity repeat in OpenFGA what the row of the role grants, which no principal decides.')]
final readonly class SyncRoleAccessCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
    ) {}
}
