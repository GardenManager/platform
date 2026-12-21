<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\Query\GetMyPermissionsQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetMyPermissionsQueryHandler;
use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Application\View\MyPermissionsView;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenantPermissions;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(GetMyPermissionsQueryHandler::class)]
#[CoversClass(MyPermissionsView::class)]
final class GetMyPermissionsQueryHandlerTest extends TestCase
{
    public function testAsksOnceWhichPermissionsOfTheCatalogThePrincipalHoldsOnTheTenant(): void
    {
        $principal = Principal::user(Uuid::v4());
        $tenantId = new Ulid();
        $permissions = new RecordedTenantPermissions(['can_view_audit_log', 'can_view_tenant']);

        $view = new GetMyPermissionsQueryHandler($permissions)(new GetMyPermissionsQuery($principal, $tenantId));

        self::assertEquals(new MyPermissionsView(['can_view_tenant', 'can_view_audit_log']), $view);
        self::assertSame([['principal' => (string) $principal, 'tenant' => (string) $tenantId, 'permissions' => TenantPermissionCatalog::PERMISSIONS]], $permissions->asked);
    }
}
