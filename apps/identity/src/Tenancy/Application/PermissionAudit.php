<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;

/**
 * The relations of a tenant that a command grants and revokes, through a membership or to the assignees of a role,
 * recorded in the audit log of the tenant in the transaction of the command, so that a command that rolls back records
 * none. The principal of the command is the actor of each record.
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
     * The user of the member gained the member relation of its group, and with it what the group may do.
     */
    public function joinedGroup(GroupMember $member): void;

    public function leftGroup(GroupMember $member): void;
}
