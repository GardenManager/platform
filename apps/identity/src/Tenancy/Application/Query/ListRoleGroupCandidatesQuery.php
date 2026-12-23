<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the groups of the tenant that a role is not assigned to, in the order of their ids: the first page, the page
 * after the group $after or the page before the group $before.
 *
 * @implements Query<GroupsView>
 */
#[RequiresPermission('can_manage_roles')]
final readonly class ListRoleGroupCandidatesQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the candidates starts after one of them or ends before one, not both.');
        }
    }
}
