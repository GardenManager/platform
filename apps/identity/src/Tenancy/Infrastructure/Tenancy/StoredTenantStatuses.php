<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use Symfony\Component\Uid\Ulid;

/**
 * The statuses of the tenants as identity stores them, read in the tenant transaction of the request.
 */
final readonly class StoredTenantStatuses implements TenantStatuses
{
    public function __construct(
        private TenantRepository $tenants,
    ) {}

    public function status(Ulid $tenantId): ?TenantStatus
    {
        $tenant = $this->tenants->find($tenantId);

        return null === $tenant ? null : TenantStatus::from($tenant->status()->value);
    }
}
