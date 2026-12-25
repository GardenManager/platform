<?php

declare(strict_types=1);

namespace GardenManager\Garden\Tests;

use Temporal\Client\WorkflowClient;

final readonly class StartedWorkflow
{
    public function start(): string
    {
        return new WorkflowClient('temporal:7233')->start('watering');
    }
}
