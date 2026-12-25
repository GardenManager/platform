<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Start;

final class WorkflowStarts
{
    /** @var list<string> */
    private array $workflows = [];

    public function enqueue(string $workflow): int
    {
        $this->workflows[] = $workflow;

        return count($this->workflows);
    }
}
