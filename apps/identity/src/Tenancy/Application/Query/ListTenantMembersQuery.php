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
 * A page of the members of the tenant in the order they joined it, with their names and emails, for who manages
 * members, groups or roles: the first page, the page after the position $after or the page before the position $before;
 * with $search, only those whose name or email has it, in any case.
 *
 * @implements Query<TenantMembersView>
 */
#[RequiresPermission('can_view_members')]
final readonly class ListTenantMembersQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
        public ?string $search = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the members starts after one of them or ends before one, not both.');
        }
    }
}
