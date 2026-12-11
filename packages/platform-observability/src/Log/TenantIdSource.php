<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

/**
 * The tenant the current work acts in, as a log line names it.
 */
interface TenantIdSource
{
    /**
     * The tenant id, or null when the work belongs to no tenant.
     */
    public function tenantId(): ?string;
}
