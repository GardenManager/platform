<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The audit log of a tenant for the users who enter it, written in the transaction of the command, whose principal is
 * the actor.
 */
interface TenantSwitchAudit
{
    /**
     * @param Uuid $userId the principal id of the user
     */
    public function entered(Ulid $tenantId, Uuid $userId): void;
}
