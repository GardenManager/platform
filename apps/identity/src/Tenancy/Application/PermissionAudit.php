<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;

/**
 * The relations of a tenant that a command grants and revokes, through a membership, a group or a role,
 * and those of the cell, through an organization admin or its operator, recorded in the audit log of the tenant or of the
 * cell in the transaction of the command, so that a command that rolls back records none. The principal of the command is the actor of each record.
 */
interface PermissionAudit
{
    public function granted(Membership $membership): void;

    public function revoked(Membership $membership): void;

    /**
     * @param list<RolePermission> $permissions each recorded as a grant of its own
     */
    public function grantedToRole(Role $role, array $permissions): void;

    /**
     * @param list<RolePermission> $permissions each recorded as a revocation of its own
     */
    public function revokedFromRole(Role $role, array $permissions): void;

    /**
     * The member or the members of the group gained the assignee relation of the role, and with it what the role permits.
     */
    public function assigned(RoleAssignment $assignment): void;

    public function unassigned(RoleAssignment $assignment): void;

    /**
     * The user of the member gained the member relation of its group, and with it what the group may do.
     */
    public function joinedGroup(GroupMember $member): void;

    public function leftGroup(GroupMember $member): void;

    /**
     * The user became an admin of the organization, also its first one.
     */
    public function organizationAdminGranted(OrganizationAdmin $admin): void;

    public function organizationAdminRevoked(OrganizationAdmin $admin): void;

    /**
     * The user who redeemed the bootstrap token became the operator of the cell.
     */
    public function cellOperatorGranted(CellBootstrap $cell): void;
}
