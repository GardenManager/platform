<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Concurrency;

/**
 * An API resource whose answers carry an ETag: the version that a PATCH of it expects.
 */
interface Versioned
{
    /**
     * The version of what a PATCH changes, from 1.
     */
    public function version(): int;
}
