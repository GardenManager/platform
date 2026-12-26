<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The access that the rows of the Tenancy module grant, as authorization tuples, a projection of those rows. A grant
 * is written after the commit, a revocation is deleted before it, so that a failure never leaves access that the rows
 * do not grant; the projector of the outbox and the reconcile write what a failure left missing.
 */
interface TenancyAccess
{
    /**
     * Writes the access of new rows once the transaction of the command commits, that of a role with its permissions,
     * unless another command revoked it or suspended the tenant meanwhile.
     * A write that fails is logged; the projector writes it from the event of the command.
     */
    public function grantAfterCommit(Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember ...$rows): void;

    /**
     * Deletes the access of rows at once, before the commit. A command calls it after it removed or changed the rows in
     * the entity manager: it writes those changes first, so that the transaction holds the locks of the rows until the
     * commit. If the commit fails, the access stays removed until the reconcile writes it again. A membership loses the
     * access of every role, since a failed change of its role may have left that of the other one.
     */
    public function revokeNow(Membership|OrganizationAdmin|GroupMember|RoleAssignment ...$rows): void;

    /**
     * Writes the access of an owner once the transaction of the command commits, as grantAfterCommit() does, and then
     * deletes that of a member, which the owner has anyway.
     */
    public function promoteAfterCommit(Membership $owner): void;

    /**
     * Writes the access of a member and then deletes that of an owner at once, before the commit, as revokeNow() does. An
     * owner is a member too, so the first write grants nothing that the rows do not, and the user keeps the tenant
     * throughout. In a tenant that was suspended meanwhile it writes nothing.
     */
    public function demoteNow(Membership $member): void;

    /**
     * Writes at once, before the commit, what the rows of the tenant grant, its roles, their assignments and its groups
     * included. A failure fails the command, whose step of a workflow runs again. It runs inside the tenant.
     */
    public function grantTenantNow(Tenant $tenant): void;

    /**
     * Deletes every tuple of a tenant and of its roles and groups that identity owns at once, before the commit, under the
     * rules of revokeNow(). It runs inside the tenant.
     */
    public function removeTenantNow(Tenant $tenant): void;

    /**
     * Makes the tuples of the tenant what its row, its memberships and the permissions of its roles grant, those rows
     * locked for share until the transaction ends. A provisioning tenant stays as its provisioning left it, and one whose
     * provisioning failed, that is suspended or being deleted grants nothing. It runs inside the tenant.
     */
    public function syncTenant(Ulid $tenantId): AccessRepair;

    /**
     * Makes the tuples of the organization what its admins grant, those rows locked for share until the transaction
     * ends. It runs outside every tenant.
     */
    public function syncOrganization(Ulid $organizationId): AccessRepair;

    /**
     * Makes the tuples of the cell, by its namespace, what the row of its bootstrap grants, the row locked for share until
     * the transaction ends; those of any other cell go. It runs outside every tenant.
     */
    public function syncCell(Uuid $cellId): AccessRepair;
}
