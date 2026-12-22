<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;

/**
 * The facts a handler reported, in order, each as its name and the id of its aggregate.
 */
final class RecordedTenancyEvents implements TenancyEvents
{
    /** @var list<array{string, string}> */
    private array $recorded = [];

    public function organizationCreated(Organization $organization): void
    {
        $this->recorded[] = ['organization.created', (string) $organization->id()];
    }

    public function tenantCreated(Tenant $tenant): void
    {
        $this->recorded[] = ['tenant.created', (string) $tenant->tenantId()];
    }

    public function membershipCreated(Membership $membership): void
    {
        $this->recorded[] = ['membership.created', (string) $membership->id()];
    }

    public function organizationAdminGranted(OrganizationAdmin $admin): void
    {
        $this->recorded[] = ['organization-admin.granted', (string) $admin->id()];
    }

    public function organizationAdminRevoked(OrganizationAdmin $admin): void
    {
        $this->recorded[] = ['organization-admin.revoked', (string) $admin->id()];
    }

    public function roleCreated(Role $role): void
    {
        $this->recorded[] = ['role.created', (string) $role->id()];
    }

    public function roleChanged(Role $role): void
    {
        $this->recorded[] = ['role.changed', (string) $role->id()];
    }

    public function roleDeleted(Role $role): void
    {
        $this->recorded[] = ['role.deleted', (string) $role->id()];
    }

    /**
     * @return list<array{string, string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
