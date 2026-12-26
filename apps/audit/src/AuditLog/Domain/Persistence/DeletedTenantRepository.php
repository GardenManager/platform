<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\DeletedTenant;
use Symfony\Component\Uid\Ulid;

/**
 * The tenants that were deleted. Row-level security shows each inside its own tenant only.
 */
interface DeletedTenantRepository
{
    public function add(DeletedTenant $tenant): void;

    public function find(Ulid $tenantId): ?DeletedTenant;
}
