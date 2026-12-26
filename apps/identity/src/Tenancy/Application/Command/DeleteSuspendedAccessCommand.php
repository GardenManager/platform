<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Deletes every tuple of a suspended tenant, its roles and its groups, inside the tenant.
 */
#[NoPermissionRequired(reason: 'A step of the suspension of the tenant, which the command that asked for it was allowed to.')]
final readonly class DeleteSuspendedAccessCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $run,
    ) {}
}
