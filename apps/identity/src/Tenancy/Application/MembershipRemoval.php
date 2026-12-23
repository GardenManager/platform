<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Removes a membership in the transaction of a command, inside its tenant, and takes its user out of every group of the
 * tenant and every role assigned to the user back: the last owner stays, the access of the membership, of the groups and
 * of the roles is revoked before the commit, and each revocation is recorded in the audit log of the tenant.
 */
final readonly class MembershipRemoval
{
    public function __construct(
        private LastOwnerPolicy $lastOwner,
        private MembershipRepository $memberships,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private GroupRepository $groups,
        private GroupMemberRemoval $groupMembers,
        private RoleAssignmentRepository $assignments,
        private RoleAssignmentRemoval $roleAssignments,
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
        $groups = $this->groups->ofUserForUpdate($tenantId, $userId);
        $assignments = $this->assignments->ofMemberForUpdate($tenantId, $userId);
        $this->roleAssignments->remove(...$assignments);
        $left = [];
        foreach ($groups as $group) {
            $left[] = $this->groupMembers->remove($group, $userId);
        }
        $this->memberships->remove($membership);
        $this->access->revokeNow($membership, ...array_filter($left), ...$assignments);
        $this->audit->revoked($membership);

        return $membership;
    }
}
