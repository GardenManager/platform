<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[TenantLess(reason: 'An organization is not tenant data: it owns tenants.')]
interface OrganizationRepository
{
    public function add(Organization $organization): void;

    /**
     * Stores the personal organization of its principal at once, or returns false when the principal has one: of
     * calls for the same principal at the same time, one stores its organization.
     */
    public function addPersonal(Organization $organization): bool;

    public function find(Ulid $organizationId): ?Organization;

    /**
     * The organization, its row locked for update until the transaction ends, so that its admins change one command at
     * a time.
     */
    public function findForUpdate(Ulid $organizationId): ?Organization;

    /**
     * Deletes the organization and its admins at once, unless it owns a tenant, also one that row-level security hides.
     *
     * @return bool false when it owns a tenant, which changes nothing
     */
    public function removeWithoutTenants(Organization $organization): bool;

    public function findPersonal(Uuid $principalId): ?Organization;
}
