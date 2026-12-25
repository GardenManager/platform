<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

interface WorkflowService
{
    public function start(string $workflow): bool;
}
