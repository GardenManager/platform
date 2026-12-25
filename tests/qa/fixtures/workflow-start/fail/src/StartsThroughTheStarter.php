<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Temporal\Starter\WorkflowService;

final readonly class StartsThroughTheStarter
{
    public function __construct(private WorkflowService $workflows) {}

    public function start(): bool
    {
        return $this->workflows->start('watering');
    }
}
