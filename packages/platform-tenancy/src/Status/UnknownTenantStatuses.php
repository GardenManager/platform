<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Status;

use Symfony\Component\Uid\Ulid;

/**
 * Knows no tenant, so every tenant-scoped request is a tenant-not-found problem: the source of a service that has
 * no source of its own yet.
 */
final readonly class UnknownTenantStatuses implements TenantStatuses
{
    public function status(Ulid $tenantId): ?TenantStatus
    {
        return null;
    }
}
