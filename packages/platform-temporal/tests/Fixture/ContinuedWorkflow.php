<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Generator;
use Temporal\Workflow;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * Continues as a new run at once.
 */
#[WorkflowInterface]
final class ContinuedWorkflow
{
    /**
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    #[WorkflowMethod(name: 'continued')]
    public function run(): Generator
    {
        return yield Workflow::continueAsNew('continued');
    }
}
