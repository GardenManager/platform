<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Temporal\Workflow\Steps;
use Generator;
use Symfony\Component\Uid\Ulid;
use Temporal\Workflow;
use Temporal\Workflow\ReturnType;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

/**
 * The workflow with which make test-workflow-replay checks itself, mounted over that of the worker. HELLO_CODE says which
 * code it is: as recorded, with its two activities swapped, or with the same change behind a version, whose first attempt of an activity
 * times out.
 */
#[WorkflowInterface]
final class HelloWorkflow
{
    /**
     * @return Generator<mixed, mixed, mixed, Ulid>
     */
    #[WorkflowMethod(name: 'hello')]
    #[ReturnType(Ulid::class)]
    public function greet(Ulid $id): Generator
    {
        $steps = Workflow::newActivityStub(HelloActivity::class, Steps::options(timeout: 2));
        $version = match (getenv('HELLO_CODE')) {
            'swapped' => 1,
            'versioned' => yield Workflow::getVersion('second-first', Workflow::DEFAULT_VERSION, 1),
            default => Workflow::DEFAULT_VERSION,
        };
        if (Workflow::DEFAULT_VERSION === $version) {
            yield $steps->first($id);
            yield $steps->second($id);
        } else {
            yield $steps->second($id);
            yield $steps->first($id);
        }

        return $id;
    }
}
