<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the members of the tenant whom a role is not assigned to themselves, in the order they joined the tenant: the
 * first page, the page after the position $after or the page before the position $before.
 *
 * @implements Query<TenantMembersView>
 */
#[RequiresPermission('can_manage_roles')]
final readonly class ListRoleMemberCandidatesQuery implements Query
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
