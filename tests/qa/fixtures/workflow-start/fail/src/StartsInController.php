<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Temporal\Client\WorkflowClient;

final readonly class StartsInController
{
    public function __invoke(): string
    {
        return WorkflowClient::create('temporal:7233')->start('watering');
    }
}
