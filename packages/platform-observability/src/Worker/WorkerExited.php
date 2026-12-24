<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Worker;

use RuntimeException;

/**
 * A request called exit() or die(), which ended its worker before the request was answered.
 */
final class WorkerExited extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The request ended its worker with exit() or die().');
    }
}
