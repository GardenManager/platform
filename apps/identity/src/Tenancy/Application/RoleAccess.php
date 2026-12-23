<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * What the assignees of a role may do in its tenant, as authorization tuples, under the rules of TenancyAccess: a
 * grant is written after the commit, a revocation is deleted before it. The principal of the command may hold the role
 * itself, so its next checks read the datastore.
 */
interface RoleAccess
{
    /**
     * Writes the permissions that a command gave the role once its transaction commits. A write that fails is logged;
     * the projector writes it from the event of the command.
     *
     * @param list<RolePermission> $permissions
     */
    public function grantAfterCommit(Principal $actor, Role $role, array $permissions): void;

    /**
     * Deletes the permissions that a command took from the role at once, before the commit, after it wrote the change of
     * the role, so that the transaction holds the lock of its row.
     *
     * @param list<RolePermission> $permissions
     */
    public function revokeNow(Principal $actor, Role $role, array $permissions): void;

    /**
     * Deletes every tuple of a role that a command removed at once, before the commit: its permissions, its assignees
     * and its tenant.
     */
    public function removeNow(Principal $actor, Role $role): void;

    /**
     * Writes the assignment of a role once the transaction of the command commits, unless another command revoked it
     * meanwhile.
     */
    public function assignAfterCommit(Principal $actor, RoleAssignment $assignment): void;

    /**
     * Deletes the assignments that a command removed at once, before the commit, after it wrote their removal.
     */
    public function unassignNow(Principal $actor, RoleAssignment ...$assignments): void;

    /**
     * Makes the tuples of the role itself, its tenant and its assignees, what its row and its assignments grant, the
     * rows locked for share until the transaction ends. It runs inside the tenant; the permissions of the role are tuples of the tenant.
     */
    public function syncRole(Ulid $tenantId, Ulid $roleId): AccessRepair;
}
