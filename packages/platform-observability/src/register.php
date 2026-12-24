<?php

declare(strict_types=1);

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Worker\WorkerExit;

Telemetry::register();
WorkerExit::register();
