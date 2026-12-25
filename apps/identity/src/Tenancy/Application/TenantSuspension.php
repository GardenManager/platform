<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Uuid;

/**
 * Asks for the workflow of the current run of a tenant that was suspended or resumed, in the transaction of the command
 * of the user.
 */
interface TenantSuspension
{
    /**
     * Deletes the access of the users of the tenant.
     */
    public function suspend(Tenant $tenant, Uuid $userId): void;

    /**
     * Writes the access of the users of the tenant again.
     */
    public function resume(Tenant $tenant, Uuid $userId): void;
}
