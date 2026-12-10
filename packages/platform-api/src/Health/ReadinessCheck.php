<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Health;

use Throwable;

/**
 * A dependency the service needs to serve requests. Services implementing it are checked by /health/ready.
 */
interface ReadinessCheck
{
    public function name(): string;

    /**
     * @throws Throwable when the dependency cannot be used
     */
    public function check(): void;
}
