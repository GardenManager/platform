<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Application\Command;

use OpenTelemetry\API\Trace\TracerInterface;

final readonly class PlantCommandHandler
{
    public function __construct(
        private TracerInterface $tracer,
    ) {}
}
