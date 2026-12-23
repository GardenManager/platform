<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\AssignedRoleView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * Every role that is assigned to a group, in the order they were assigned.
 *
 * @implements Query<list<AssignedRoleView>>
 */
#[RequiresPermission('can_manage_groups')]
final readonly class ListGroupRolesQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
    ) {}
}
