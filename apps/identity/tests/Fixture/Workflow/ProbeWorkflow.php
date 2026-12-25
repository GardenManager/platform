<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use Generator;
use Temporal\Activity\ActivityOptions;
use Temporal\Common\RetryOptions;
use Temporal\Workflow;
use Temporal\Workflow\ReturnType;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * The workflow that make test-workflow-start asks for: one activity. Dev and test environments only.
 */
#[WorkflowInterface]
final class ProbeWorkflow
{
    /**
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    #[WorkflowMethod(name: 'start-probe')]
    #[ReturnType('string')]
    public function run(string $tenantId, string $probeId): Generator
    {
        $activity = Workflow::newActivityStub(
            ProbeActivity::class,
            ActivityOptions::new()
                ->withStartToCloseTimeout(30)
                ->withRetryOptions(RetryOptions::new()->withInitialInterval(1)->withMaximumAttempts(5)),
        );

        return yield $activity->record($tenantId, $probeId);
    }
}
