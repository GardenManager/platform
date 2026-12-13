<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Status;

use Symfony\Component\Uid\Ulid;

/**
 * The statuses of the tenants, which TenantStatusGate asks on every tenant-scoped request. An application aliases
 * it to its source; only the dev and test environments have a default, StubTenantStatuses.
 */
interface TenantStatuses
{
    /**
     * The status of the tenant, or null when there is no such tenant.
     */
    public function status(Ulid $tenantId): ?TenantStatus;
}
