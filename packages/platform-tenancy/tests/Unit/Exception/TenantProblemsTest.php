<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Exception;

use GardenManager\Platform\Tenancy\Exception\TenantAccessRevoked;
use GardenManager\Platform\Tenancy\Exception\TenantDeleting;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioning;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioningFailed;
use GardenManager\Platform\Tenancy\Exception\TenantSuspended;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantNotFound::class)]
#[CoversClass(TenantProvisioning::class)]
#[CoversClass(TenantProvisioningFailed::class)]
#[CoversClass(TenantSuspended::class)]
#[CoversClass(TenantDeleting::class)]
#[CoversClass(TenantAccessRevoked::class)]
final class TenantProblemsTest extends TestCase
{
    private const string TENANT = '01JF8ZQ7W5W9W1G3Q9V6Y2T3K4';

    public function testEachStatusHasAStableTypeTitleAndStatus(): void
    {
        $tenant = Ulid::fromString(self::TENANT);
        $problems = [TenantNotFound::tenant($tenant), TenantProvisioning::tenant($tenant), TenantProvisioningFailed::tenant($tenant), TenantSuspended::tenant($tenant), TenantDeleting::tenant($tenant)];

        self::assertSame([
            ['tenant-not-found', 'Tenant not found', 404, 'There is no tenant 01JF8ZQ7W5W9W1G3Q9V6Y2T3K4.'],
            ['tenant-provisioning', 'Tenant provisioning', 409, 'Tenant 01JF8ZQ7W5W9W1G3Q9V6Y2T3K4 is still being provisioned.'],
            ['tenant-provisioning-failed', 'Tenant provisioning failed', 409, 'The provisioning of tenant 01JF8ZQ7W5W9W1G3Q9V6Y2T3K4 failed.'],
            ['tenant-suspended', 'Tenant suspended', 403, 'Tenant 01JF8ZQ7W5W9W1G3Q9V6Y2T3K4 is suspended.'],
            ['tenant-deleting', 'Tenant being deleted', 410, 'Tenant 01JF8ZQ7W5W9W1G3Q9V6Y2T3K4 is being deleted.'],
        ], array_map(static fn($problem): array => [$problem->type(), $problem->title(), $problem->status(), $problem->getMessage()], $problems));
        foreach ($problems as $problem) {
            self::assertSame(['tenant_id' => self::TENANT], $problem->context());
        }
    }

    public function testARefusedMembershipNamesNeitherTheTenantNorWhyToTheClient(): void
    {
        $problem = TenantAccessRevoked::tenant(Ulid::fromString(self::TENANT), 'can_view_tenant');

        self::assertSame(
            ['tenant-access-revoked', 'Tenant access revoked', 403, 'You are no member of this tenant.'],
            [$problem->type(), $problem->title(), $problem->status(), $problem->getMessage()],
        );
        self::assertSame(['tenant_id' => self::TENANT, 'permission' => 'can_view_tenant'], $problem->context());
        self::assertSame(self::TENANT, $problem->tenantId->toString());
        self::assertSame('can_view_tenant', $problem->permission);
    }
}
