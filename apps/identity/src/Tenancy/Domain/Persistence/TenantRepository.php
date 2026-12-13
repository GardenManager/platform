<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Ulid;

/**
 * The tenants. Row-level security shows a tenant only inside its own tenant transaction.
 */
interface TenantRepository
{
    public function add(Tenant $tenant): void;

    public function find(Ulid $tenantId): ?Tenant;
}
