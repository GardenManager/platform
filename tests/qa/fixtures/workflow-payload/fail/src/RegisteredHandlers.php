<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Temporal\Workflow;
use Temporal\Workflow\WorkflowContextInterface;

final readonly class RegisteredHandlers
{
    public function register(WorkflowContextInterface $context): int
    {
        $context->registerDynamicUpdate(static fn(string $name): string => $name);

        return Workflow::registerSignal('rename', static fn(string $email): string => $email);
    }
}
