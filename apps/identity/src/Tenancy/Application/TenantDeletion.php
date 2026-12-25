<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Uuid;

/**
 * Asks for the workflow that removes a tenant, for its current run, in the transaction of the command of the user.
 */
interface TenantDeletion
{
    public function start(Tenant $tenant, Uuid $userId): void;
}
