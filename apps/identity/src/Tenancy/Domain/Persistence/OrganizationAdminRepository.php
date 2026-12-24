<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[TenantLess(reason: 'An organization admin is not tenant data: the organization owns tenants.')]
interface OrganizationAdminRepository
{
    public function add(OrganizationAdmin $admin): void;

    public function ofUser(Ulid $organizationId, Uuid $userId): ?OrganizationAdmin;

    /**
     * The user as an admin of the organization, the row locked for share until the transaction ends, so that it is not
     * removed meanwhile.
     */
    public function ofUserForShare(Ulid $organizationId, Uuid $userId): ?OrganizationAdmin;

    /**
     * The admins of the organization, their rows locked for share until the transaction ends, so that none is removed
     * meanwhile.
     *
     * @return list<OrganizationAdmin>
     */
    public function ofOrganizationForShare(Ulid $organizationId): array;

    /**
     * The admins of the organization, their rows locked for update in the order of their ids until the transaction
     * ends.
     *
     * @return list<OrganizationAdmin>
     */
    public function ofOrganizationForUpdate(Ulid $organizationId): array;

    public function remove(OrganizationAdmin $admin): void;
}
