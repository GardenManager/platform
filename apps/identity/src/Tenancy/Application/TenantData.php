<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Uid\Ulid;

/**
 * What a tenant that is being deleted holds: its invitations, groups, roles and memberships, and who had them. Each
 * leaves its deletion or its revocation in the audit log of the tenant; other services learn of the deletion of the tenant
 * alone. The tuples went before.
 */
final readonly class TenantData
{
    public function __construct(
        private RoleAssignmentRepository $assignments,
        private GroupMemberRepository $groupMembers,
        private InvitationRepository $invitations,
        private GroupRepository $groups,
        private RoleRepository $roles,
        private MembershipRepository $memberships,
        private PermissionAudit $audit,
    ) {}

    /**
     * Removes at most $limit rows of the tenant, those first that reference others.
     */
    public function remove(Tenant $tenant, int $limit): void
    {
        $tenantId = $tenant->tenantId();
        $left = $limit;
        foreach ($this->assignments->ofTenant($tenantId, $left) as $assignment) {
            $this->assignments->remove($assignment);
            $this->audit->unassigned($assignment);
            --$left;
        }
        foreach ($left > 0 ? $this->groupMembers->ofTenant($tenantId, $left) : [] as $member) {
            $this->groupMembers->remove($member);
            $this->audit->leftGroup($member);
            --$left;
        }
        foreach ($left > 0 ? $this->invitations->newestOlderThan($tenantId, null, $left) : [] as $invitation) {
            $this->invitations->remove($invitation);
            --$left;
        }
        foreach ($left > 0 ? $this->groups->ofTenantAfter($tenantId, null, $left) : [] as $group) {
            $this->groups->remove($group);
            --$left;
        }
        foreach ($left > 0 ? $this->roles->ofTenantAfter($tenantId, null, $left) : [] as $role) {
            $this->roles->remove($role);
            $this->audit->revokedFromRole($role, $role->permissions());
            --$left;
        }
        foreach ($left > 0 ? $this->memberships->ofTenantAfter($tenantId, null, $left) : [] as $membership) {
            $this->memberships->remove($membership);
            $this->audit->revoked($membership);
        }
    }

    public function isEmpty(Ulid $tenantId): bool
    {
        return [] === $this->memberships->ofTenantAfter($tenantId, null, 1)
            && [] === $this->roles->ofTenantAfter($tenantId, null, 1)
            && [] === $this->groups->ofTenantAfter($tenantId, null, 1)
            && [] === $this->invitations->newestOlderThan($tenantId, null, 1)
            && [] === $this->groupMembers->ofTenant($tenantId, 1)
            && [] === $this->assignments->ofTenant($tenantId, 1);
    }
}
