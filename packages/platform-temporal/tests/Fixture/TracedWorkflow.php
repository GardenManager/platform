<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Generator;
use Temporal\Activity\ActivityOptions;
use Temporal\Workflow;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * Logs a line, runs one activity and completes with its result.
 */
#[WorkflowInterface]
final class TracedWorkflow
{
    public const string LINE = 'The workflow waits for its activity.';

    /**
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    #[WorkflowMethod(name: 'traced')]
    public function run(): Generator
    {
        Workflow::getLogger()->info(self::LINE);

        return yield Workflow::newActivityStub(TracedActivity::class, ActivityOptions::new()->withStartToCloseTimeout(10))->work();
    }
}
