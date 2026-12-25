<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;

/**
 * Asks for the workflow that gives a provisioning tenant its owner, its default roles and their access and activates it,
 * in the transaction of a command.
 */
interface TenantProvisioning
{
    public function start(Tenant $tenant): void;

    /**
     * Starts another run for a tenant whose provisioning ended before.
     */
    public function restart(Tenant $tenant): void;
}
