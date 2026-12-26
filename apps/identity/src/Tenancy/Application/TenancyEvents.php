<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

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
 * The facts of the Tenancy module that other services learn of, written with the state change in the transaction of
 * the command. They carry identifiers, the permissions of a role and the expiry of an invitation, never a name or an
 * address.
 */
interface TenancyEvents
{
    public function organizationCreated(Organization $organization): void;

    /**
     * The personal organization of a user is gone, and its admins with it.
     */
    public function organizationDeleted(Organization $organization): void;

    public function tenantCreated(Tenant $tenant): void;

    /**
     * The tenant refuses its users, and their access is gone.
     */
    public function tenantSuspended(Tenant $tenant): void;

    /**
     * A suspended tenant takes its users again, who have their access back.
     */
    public function tenantResumed(Tenant $tenant): void;

    /**
     * The tenant is gone, and with it everything that belonged to it, which has no facts of its own.
     */
    public function tenantDeleted(Tenant $tenant): void;

    public function membershipCreated(Membership $membership): void;

    /**
     * The role of the membership changed: a member became an owner, or an owner a member.
     */
    public function membershipChanged(Membership $membership): void;

    /**
     * The user is no member of the tenant any more; their groups and role assignments went with facts of their own.
     */
    public function membershipRevoked(Membership $membership, MembershipEnd $end): void;

    /**
     * An admin of the organization made the user an admin too; the first admin of an organization comes with its
     * creation.
     */
    public function organizationAdminGranted(OrganizationAdmin $admin): void;

    public function organizationAdminRevoked(OrganizationAdmin $admin): void;

    /**
     * The user who redeemed the bootstrap token became the operator of the cell.
     */
    public function cellOperatorGranted(CellBootstrap $cell): void;

    public function roleCreated(Role $role): void;

    /**
     * The name or the permissions of the role changed.
     */
    public function roleChanged(Role $role): void;

    /**
     * The role is gone, and its assignments with it.
     */
    public function roleDeleted(Role $role): void;

    public function groupCreated(Group $group): void;

    /**
     * The name or the description of the group changed.
     */
    public function groupChanged(Group $group): void;

    /**
     * The group is gone, and its members with it.
     */
    public function groupDeleted(Group $group): void;

    public function groupMemberAdded(GroupMember $member): void;

    public function groupMemberRemoved(GroupMember $member): void;

    /**
     * A role was assigned to a member of the tenant or to a group.
     */
    public function roleAssigned(RoleAssignment $assignment): void;

    /**
     * The assignment is gone, and the role stays: it was taken back, or its member or its group is gone.
     */
    public function roleUnassigned(RoleAssignment $assignment): void;

    public function invitationCreated(Invitation $invitation): void;

    public function invitationResent(Invitation $invitation): void;

    public function invitationRevoked(Invitation $invitation): void;

    public function invitationAccepted(Invitation $invitation, Membership $membership): void;
}
