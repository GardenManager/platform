<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;

/**
 * Makes a member an owner and an owner a member in the transaction of a command that holds the locks of the tenant, of
 * its owners and of the membership, with the event and the record in the audit log. The groups and roles of the member
 * stay.
 */
final readonly class OwnershipChange
{
    public function __construct(
        private TenancyEvents $events,
        private PermissionAudit $audit,
        private TenancyAccess $access,
    ) {}

    /**
     * An owner stays one and only has the tuple written again.
     */
    public function promote(Membership $membership): void
    {
        if ($membership->changeRole(MembershipRole::Owner)) {
            $this->events->membershipChanged($membership);
            $this->audit->granted($membership);
        }
        $this->access->promoteAfterCommit($membership);
    }

    public function demote(Membership $owner): void
    {
        $this->audit->revoked($owner);
        $owner->changeRole(MembershipRole::Member);
        $this->events->membershipChanged($owner);
        $this->access->demoteNow($owner);
    }
}
