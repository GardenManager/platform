<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;

/**
 * The facts of the Tenancy module that other services learn of, written with the state change in the transaction of
 * the command. They carry identifiers only.
 */
interface TenancyEvents
{
    public function organizationCreated(Organization $organization): void;

    public function tenantCreated(Tenant $tenant): void;

    public function membershipCreated(Membership $membership): void;
}
