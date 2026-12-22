<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\RolePermissionView;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListRolePermissionsQueryHandler
{
    /**
     * @return list<RolePermissionView>
     */
    public function __invoke(ListRolePermissionsQuery $query): array
    {
        return array_map(RolePermissionView::of(...), RolePermission::cases());
    }
}
