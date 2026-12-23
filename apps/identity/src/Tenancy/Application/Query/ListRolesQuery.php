<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\RolesView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A page of the roles of the tenant in the order of their ids, the default roles first: the first page, the page after
 * the role $after or the page before the role $before. With $unassignedToMember or $unassignedToGroup it holds only the
 * roles that are not assigned to that member itself or to that group.
 *
 * @implements Query<RolesView>
 */
#[RequiresPermission('can_manage_roles')]
final readonly class ListRolesQuery implements Query
{
    /**
     * @param Uuid|null $unassignedToMember the principal id of a member of the tenant
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
        public ?Uuid $unassignedToMember = null,
        public ?Ulid $unassignedToGroup = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the roles starts after a role or ends before one, not both.');
        }
    }
}
