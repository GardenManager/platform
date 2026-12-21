<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;

/**
 * The permissions that the memberships of a command grant and revoke, recorded in the audit log of their tenant in the
 * transaction of the command, so that a command that rolls back records none. The principal of the command is the
 * actor of each record.
 */
interface PermissionAudit
{
    public function granted(Membership $membership): void;

    public function revoked(Membership $membership): void;
}
