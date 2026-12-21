<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A tenant keeps an owner, so that it can be administered from inside. The owners of the tenant are locked before the
 * membership that changes, so that of two owners who stop being owners at the same time the second sees the first gone.
 */
final readonly class LastOwnerPolicy
{
    public function __construct(
        private MembershipRepository $memberships,
    ) {}

    /**
     * The membership of the user in the tenant, locked for update together with every owner of the tenant until the
     * transaction ends, when it may be removed or demoted: it is no owner, or another owner remains.
     *
     * @throws MembershipNotFound
     * @throws TenantLastOwner
     */
    public function lockForRemovalOrDemotion(Ulid $tenantId, Uuid $userId): Membership
    {
        $owners = $this->memberships->ownersOfTenantForUpdate($tenantId);
        $membership = $this->memberships->ofUserForUpdate($tenantId, $userId) ?? throw MembershipNotFound::ofUser($tenantId, $userId);

        return match ($membership->role()) {
            MembershipRole::Owner => self::ownerWithAnother($membership, $owners),
            MembershipRole::Member => $membership,
        };
    }

    /**
     * @param list<Membership> $owners
     *
     * @throws TenantLastOwner
     */
    private static function ownerWithAnother(Membership $owner, array $owners): Membership
    {
        foreach ($owners as $other) {
            if (!$other->id()->equals($owner->id())) {
                return $owner;
            }
        }

        throw TenantLastOwner::of($owner->tenantId(), $owner->id());
    }
}
