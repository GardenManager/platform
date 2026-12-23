<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant and the members of a group as authorization tuples, under the rules of TenancyAccess, which writes those
 * of a new group and of a new member and deletes that of a member who leaves.
 */
interface GroupAccess
{
    /**
     * Deletes every tuple of a group that a command removed at once, before the commit: its members, its tenant and the
     * roles that $assignments assigned to it. It writes the changes of the command first, so that the transaction holds
     * the locks of the rows. The principal of the command may be a member, so its next checks read the datastore.
     */
    public function removeNow(Principal $actor, Group $group, RoleAssignment ...$assignments): void;

    /**
     * Makes the tuples of the group what its row and its members grant, the row locked for share until the transaction
     * ends. It runs inside the tenant.
     */
    public function syncGroup(Ulid $tenantId, Ulid $groupId): AccessRepair;
}
