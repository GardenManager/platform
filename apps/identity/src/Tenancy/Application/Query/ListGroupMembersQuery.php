<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\GroupMembersView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the members of a group in the order they joined it, with the names and emails of the users: the first page,
 * the page after the position $after or the page before the position $before.
 *
 * @implements Query<GroupMembersView>
 */
#[RequiresPermission('can_manage_groups')]
final readonly class ListGroupMembersQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the members of a group starts after one of them or ends before one, not both.');
        }
    }
}
