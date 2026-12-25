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
 * The workflow of make test-temporal: one activity. Dev and test environments only.
 */
#[WorkflowInterface]
final class HelloWorkflow
{
    /**
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    #[WorkflowMethod(name: 'hello')]
    #[ReturnType(Greeting::class)]
    public function greet(GreetingRequest $request): Generator
    {
        $activity = Workflow::newActivityStub(
            HelloActivity::class,
            ActivityOptions::new()
                ->withStartToCloseTimeout(30)
                ->withRetryOptions(RetryOptions::new()->withInitialInterval(1)->withMaximumAttempts(3)),
        );

        return yield $activity->greet($request);
    }
}
