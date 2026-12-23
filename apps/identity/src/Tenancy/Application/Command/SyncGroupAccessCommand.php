<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Makes the authorization tuples of the group what its row and its members grant, inside its tenant.
 */
#[NoPermissionRequired(reason: 'The projector and the reconcile of identity repeat in OpenFGA what the rows of the group grant, which no principal decides.')]
final readonly class SyncGroupAccessCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
    ) {}
}
