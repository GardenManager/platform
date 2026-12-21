<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Makes the authorization tuples of the tenant what its rows grant, inside the tenant.
 */
#[NoPermissionRequired(reason: 'The projector and the reconcile of identity repeat in OpenFGA what the rows of the tenant grant, which no principal decides.')]
final readonly class SyncTenantAccessCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
