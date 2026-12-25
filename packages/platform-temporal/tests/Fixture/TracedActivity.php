<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activity of TracedWorkflow, which WorkflowTasks answers in its place.
 */
#[ActivityInterface(prefix: 'traced.')]
final class TracedActivity
{
    #[ActivityMethod(name: 'work')]
    public function work(): string
    {
        return 'done';
    }
}
