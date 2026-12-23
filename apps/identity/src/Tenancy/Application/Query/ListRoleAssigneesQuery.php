<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\RoleAssigneesView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the members and groups that a role is assigned to, in the order they were assigned it: the first page, the
 * page after the position $after or the page before the position $before.
 *
 * @implements Query<RoleAssigneesView>
 */
#[RequiresPermission('can_manage_roles')]
final readonly class ListRoleAssigneesQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the assignees of a role starts after one of them or ends before one, not both.');
        }
    }
}
