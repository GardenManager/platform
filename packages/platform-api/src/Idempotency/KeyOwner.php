<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

/**
 * Whose idempotency keys the current request uses. PlatformCqrsBundle provides it from the CurrentPrincipal.
 */
interface KeyOwner
{
    /**
     * @return non-empty-string the principal of the request, such as user:<principal id>
     */
    public function owner(): string;
}
