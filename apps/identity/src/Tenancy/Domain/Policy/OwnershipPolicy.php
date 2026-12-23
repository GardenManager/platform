<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnerRemovalNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnershipChangeNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use Symfony\Component\Uid\Uuid;

/**
 * An owner of the tenant or an admin of its organization decides who owns it. Who manages the members through a role
 * neither makes nor removes an owner.
 *
 * Both methods decide from the rows and lock the owners of the tenant as LastOwnerPolicy does, so that an owner whom
 * someone removes or demotes at the same time decides nothing any more.
 */
final readonly class OwnershipPolicy
{
    public function __construct(
        private MembershipRepository $memberships,
        private OrganizationAdminRepository $organizationAdmins,
    ) {}

    /**
     * @throws OwnerRemovalNotAllowed when the user is an owner and the remover does not decide who owns the tenant
     */
    public function assertMayRemove(Uuid $removerId, Tenant $tenant, Uuid $userId): void
    {
        $owners = $this->memberships->ownersOfTenantForUpdate($tenant->tenantId());
        if (self::isAmong($owners, $userId) && !$this->decides($owners, $tenant, $removerId)) {
            throw OwnerRemovalNotAllowed::by($removerId, $tenant->tenantId(), $userId);
        }
    }

    /**
     * @return list<Membership> the owners of the tenant
     *
     * @throws OwnershipChangeNotAllowed
     */
    public function lockForChange(Uuid $actorId, Tenant $tenant): array
    {
        $owners = $this->memberships->ownersOfTenantForUpdate($tenant->tenantId());

        return $this->decides($owners, $tenant, $actorId) ? $owners : throw OwnershipChangeNotAllowed::by($actorId, $tenant->tenantId());
    }

    /**
     * @param list<Membership> $owners
     */
    private function decides(array $owners, Tenant $tenant, Uuid $userId): bool
    {
        return self::isAmong($owners, $userId) || null !== $this->organizationAdmins->ofUser($tenant->organizationId(), $userId);
    }

    /**
     * @param list<Membership> $owners
     */
    private static function isAmong(array $owners, Uuid $userId): bool
    {
        return array_any($owners, static fn(Membership $owner): bool => $owner->userId()->equals($userId));
    }
}
