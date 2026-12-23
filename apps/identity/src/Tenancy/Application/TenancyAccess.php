<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Ulid;

/**
 * The access that the rows of the Tenancy module grant, as authorization tuples, a projection of those rows. A grant
 * is written after the commit, a revocation is deleted before it, so that a failure never leaves access that the rows
 * do not grant; the projector of the outbox and the reconcile write what a failure left missing.
 */
interface TenancyAccess
{
    /**
     * Writes the access of new rows once the transaction of the command commits, that of a role with its permissions,
     * unless another command revoked it meanwhile. A write that fails is logged; the projector writes it from the event
     * of the command.
     */
    public function grantAfterCommit(Tenant|Membership|OrganizationAdmin|Role|Group|GroupMember ...$rows): void;

    /**
     * Deletes the access of rows at once, before the commit. A command calls it after it removed or changed the rows in
     * the entity manager: it writes those changes first, so that the transaction holds the locks of the rows until the
     * commit. If the commit fails, the access stays removed until the reconcile writes it again.
     */
    public function revokeNow(Membership|OrganizationAdmin|GroupMember|RoleAssignment ...$rows): void;

    /**
     * Makes the tuples of the tenant what its row, its memberships and the permissions of its roles grant, those rows
     * locked for share until the transaction ends. It runs inside the tenant.
     */
    public function syncTenant(Ulid $tenantId): AccessRepair;

    /**
     * Makes the tuples of the organization what its admins grant, those rows locked for share until the transaction
     * ends. It runs outside every tenant.
     */
    public function syncOrganization(Ulid $organizationId): AccessRepair;
}
