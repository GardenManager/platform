<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\RoleView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * @implements Query<RoleView>
 */
#[RequiresPermission('can_manage_roles')]
final readonly class GetRoleQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
    ) {}
}
