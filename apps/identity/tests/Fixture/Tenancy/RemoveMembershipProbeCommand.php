<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Removes the membership of a user in the tenant and revokes its access, as a command that removes a membership will.
 */
#[NoPermissionRequired(reason: 'A test of the revocation of identity removes a membership without the permission that a real command will need.')]
final readonly class RemoveMembershipProbeCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Uuid $userId,
    ) {}
}
