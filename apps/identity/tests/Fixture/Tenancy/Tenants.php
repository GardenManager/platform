<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Tenants in memory whose provisioning ended, or in any other status.
 */
final class Tenants
{
    public static function active(Ulid $tenantId, Organization $organization, string $name, DateTimeImmutable $now): Tenant
    {
        return self::in(TenantStatus::Active, $tenantId, $organization, $name, Uuid::v4(), $now);
    }

    public static function in(TenantStatus $status, Ulid $tenantId, Organization $organization, string $name, Uuid $founderId, DateTimeImmutable $now): Tenant
    {
        $tenant = Tenant::provision($tenantId, $organization, $name, $founderId, $now);
        if (TenantStatus::Failed === $status) {
            $tenant->failProvisioning($now);
        }
        if (TenantStatus::Active === $status || TenantStatus::Suspended === $status) {
            $tenant->activate($now);
        }
        if (TenantStatus::Suspended === $status) {
            $tenant->suspend($now);
        }
        if (TenantStatus::Deleting === $status) {
            $tenant->startDeletion($now);
        }

        return $tenant;
    }
}
