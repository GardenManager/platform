<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

/**
 * Which routes are those of a tenant, by their path; PlatformTenancyBundle answers it.
 */
interface TenantPaths
{
    public function covers(string $routePath): bool;
}
