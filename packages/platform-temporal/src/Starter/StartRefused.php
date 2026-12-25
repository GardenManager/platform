<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use RuntimeException;
use Throwable;

final class StartRefused extends RuntimeException
{
    /**
     * @param string $reason the name of the gRPC status, such as INVALID_ARGUMENT
     */
    public function __construct(public readonly string $reason, Throwable $previous)
    {
        parent::__construct($previous->getMessage(), previous: $previous);
    }
}
