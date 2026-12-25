<?php

declare(strict_types=1);

namespace Temporal\Workflow;

interface WorkflowContextInterface
{
    public function registerDynamicUpdate(callable $handler): self;
}
