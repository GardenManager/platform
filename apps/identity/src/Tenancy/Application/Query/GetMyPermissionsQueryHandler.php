<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Application\TenantPermissions;
use GardenManager\Identity\Tenancy\Application\View\MyPermissionsView;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetMyPermissionsQueryHandler
{
    public function __construct(
        private TenantPermissions $permissions,
    ) {}

    public function __invoke(GetMyPermissionsQuery $query): MyPermissionsView
    {
        return new MyPermissionsView($this->permissions->held($query->principal, $query->tenantId, TenantPermissionCatalog::PERMISSIONS));
    }
}
