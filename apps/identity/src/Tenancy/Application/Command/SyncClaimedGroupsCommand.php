<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Makes the groups of the tenant that a claim put the member into those that their access token names now, inside the
 * tenant. Members added by hand stay.
 */
#[NoPermissionRequired(reason: 'The operator of the cell mapped the values of the claim to the groups, and identity carries that out.')]
final readonly class SyncClaimedGroupsCommand implements Command
{
    /**
     * @param Uuid       $userId   the principal id of the member
     * @param list<Ulid> $groupIds the groups of the tenant that the claim maps to
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Uuid $userId,
        public array $groupIds,
    ) {}
}
