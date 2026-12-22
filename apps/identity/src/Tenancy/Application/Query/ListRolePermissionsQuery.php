<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\RolePermissionView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

/**
 * The catalog of the permissions that a role may hold, in its order.
 *
 * @implements Query<list<RolePermissionView>>
 */
#[NoPermissionRequired(reason: 'The catalog is the same for every principal and tells nothing of a tenant, a role or a user.')]
final readonly class ListRolePermissionsQuery implements Query
{
    public function __construct(
        public Principal $principal,
    ) {}
}
