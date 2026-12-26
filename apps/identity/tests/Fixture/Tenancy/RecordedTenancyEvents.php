<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipEnd;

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

    public function organizationDeleted(Organization $organization): void
    {
        $this->recorded[] = ['organization.deleted', (string) $organization->id()];
    }

    public function tenantCreated(Tenant $tenant): void
    {
        $this->recorded[] = ['tenant.created', (string) $tenant->tenantId()];
    }

    public function tenantSuspended(Tenant $tenant): void
    {
        $this->recorded[] = ['tenant.suspended', (string) $tenant->tenantId()];
    }

    public function tenantResumed(Tenant $tenant): void
    {
        $this->recorded[] = ['tenant.resumed', (string) $tenant->tenantId()];
    }

    public function tenantDeleted(Tenant $tenant): void
    {
        $this->recorded[] = ['tenant.deleted', (string) $tenant->tenantId()];
    }

    public function membershipCreated(Membership $membership): void
    {
        $this->recorded[] = ['membership.created', (string) $membership->id()];
    }

    public function membershipChanged(Membership $membership): void
    {
        $this->recorded[] = ['membership.changed', (string) $membership->id()];
    }

    public function membershipRevoked(Membership $membership, MembershipEnd $end): void
    {
        $this->recorded[] = ['membership.revoked', (string) $membership->id()];
    }

    public function organizationAdminGranted(OrganizationAdmin $admin): void
    {
        $this->recorded[] = ['organization-admin.granted', (string) $admin->id()];
    }

    public function organizationAdminRevoked(OrganizationAdmin $admin): void
    {
        $this->recorded[] = ['organization-admin.revoked', (string) $admin->id()];
    }

    public function cellOperatorGranted(CellBootstrap $cell): void
    {
        $this->recorded[] = ['cell-operator.granted', (string) $cell->id()];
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

    public function groupCreated(Group $group): void
    {
        $this->recorded[] = ['group.created', (string) $group->id()];
    }

    public function groupChanged(Group $group): void
    {
        $this->recorded[] = ['group.changed', (string) $group->id()];
    }

    public function groupDeleted(Group $group): void
    {
        $this->recorded[] = ['group.deleted', (string) $group->id()];
    }

    public function groupMemberAdded(GroupMember $member): void
    {
        $this->recorded[] = ['group.member-added', (string) $member->group()->id()];
    }

    public function groupMemberRemoved(GroupMember $member): void
    {
        $this->recorded[] = ['group.member-removed', (string) $member->group()->id()];
    }

    public function roleAssigned(RoleAssignment $assignment): void
    {
        $this->recorded[] = ['role-assignment.created', (string) $assignment->id()];
    }

    public function roleUnassigned(RoleAssignment $assignment): void
    {
        $this->recorded[] = ['role-assignment.deleted', (string) $assignment->id()];
    }

    public function invitationCreated(Invitation $invitation): void
    {
        $this->recorded[] = ['invitation.created', (string) $invitation->id()];
    }

    public function invitationResent(Invitation $invitation): void
    {
        $this->recorded[] = ['invitation.resent', (string) $invitation->id()];
    }

    public function invitationRevoked(Invitation $invitation): void
    {
        $this->recorded[] = ['invitation.revoked', (string) $invitation->id()];
    }

    public function invitationAccepted(Invitation $invitation, Membership $membership): void
    {
        $this->recorded[] = ['invitation.accepted', (string) $invitation->id()];
    }

    /**
     * @return list<array{string, string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
