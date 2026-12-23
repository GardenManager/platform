<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Ends the membership of the principal in the tenant, with every group and role they have there. It runs inside the
 * tenant.
 */
#[NoPermissionRequired(reason: 'A user ends only their own membership, which the principal of the message names.')]
final readonly class LeaveTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
