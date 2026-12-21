<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Removes a membership in the transaction of a command, inside its tenant: the last owner stays, and the access of the
 * membership is revoked before the commit.
 */
final readonly class MembershipRemoval
{
    public function __construct(
        private LastOwnerPolicy $lastOwner,
        private MembershipRepository $memberships,
        private TenancyAccess $access,
    ) {}

    /**
     * @return Membership the removed membership
     *
     * @throws MembershipNotFound
     * @throws TenantLastOwner
     */
    public function remove(Ulid $tenantId, Uuid $userId): Membership
    {
        $membership = $this->lastOwner->lockForRemovalOrDemotion($tenantId, $userId);
        $this->memberships->remove($membership);
        $this->access->revokeNow($membership);

        return $membership;
    }
}
