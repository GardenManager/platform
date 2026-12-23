<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnerRemovalNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Who manages the members of a tenant through a role removes no owner: that takes an owner of the tenant or an admin of
 * its organization.
 */
final readonly class OwnerRemovalPolicy
{
    public function __construct(
        private MembershipRepository $memberships,
        private OrganizationAdminRepository $organizationAdmins,
    ) {}

    /**
     * Locks the owners of the tenant as LastOwnerPolicy does, so that an owner whom someone removes at the same time
     * removes nobody any more.
     *
     * @throws OwnerRemovalNotAllowed
     */
    public function assertMayRemove(Uuid $removerId, Tenant $tenant, Uuid $userId): void
    {
        $owners = $this->memberships->ownersOfTenantForUpdate($tenant->tenantId());
        $owns = static fn(Uuid $id): bool => array_any($owners, static fn(Membership $owner): bool => $owner->userId()->equals($id));
        if (!$owns($userId) || $owns($removerId) || null !== $this->organizationAdmins->ofUser($tenant->organizationId(), $removerId)) {
            return;
        }

        throw OwnerRemovalNotAllowed::by($removerId, $tenant->tenantId(), $userId);
    }
}
