<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Infrastructure\Tenancy;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\StoredTenantStatuses;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(StoredTenantStatuses::class)]
final class StoredTenantStatusesTest extends TestCase
{
    public function testAnswersTheStatusOfEveryStoredTenantAndNullForAnyOther(): void
    {
        $now = new DateTimeImmutable('2026-12-13 09:00:00+00:00');
        $organization = Organization::create(Organization::newId(), 'Riverside Allotments', $now);
        $provisioning = Tenant::provision(Tenant::newId(), $organization, 'North plots', Uuid::v4(), $now);
        $active = Tenant::provision(Tenant::newId(), $organization, 'South plots', Uuid::v4(), $now);
        $active->activate($now);
        $suspended = Tenant::provision(Tenant::newId(), $organization, 'East plots', Uuid::v4(), $now);
        $suspended->activate($now);
        $suspended->suspend($now);
        $deleting = Tenant::provision(Tenant::newId(), $organization, 'West plots', Uuid::v4(), $now);
        $deleting->startDeletion($now);
        $tenants = new InMemoryTenantRepository();
        $statuses = new StoredTenantStatuses($tenants);

        foreach ([$provisioning, $active, $suspended, $deleting] as $tenant) {
            $tenants->add($tenant);
        }

        self::assertSame(
            [TenantStatus::Provisioning, TenantStatus::Active, TenantStatus::Suspended, TenantStatus::Deleting, null],
            array_map($statuses->status(...), [$provisioning->tenantId(), $active->tenantId(), $suspended->tenantId(), $deleting->tenantId(), new Ulid()]),
        );
    }
}
