<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The limits of the invitation emails, of which a new and a resent invitation each send one.
 */
interface InvitationLimits
{
    /**
     * Counts one more email of the user, in all of their tenants together, and of the tenant, or throws when that is
     * one too many for either of them, or when it cannot be counted.
     */
    public function countEmail(Uuid $senderId, Ulid $tenantId): void;
}
