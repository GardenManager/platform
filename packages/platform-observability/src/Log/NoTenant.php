<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

/**
 * The tenant source of a service that resolves no tenant.
 */
final readonly class NoTenant implements TenantIdSource
{
    public function tenantId(): ?string
    {
        return null;
    }
}
