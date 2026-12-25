<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Temporal\Workflow;

final readonly class WateringWorkflow
{
    public function run(): string
    {
        return Workflow::now();
    }
}
