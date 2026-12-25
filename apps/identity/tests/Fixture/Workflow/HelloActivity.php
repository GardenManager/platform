<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Temporal\Activity;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activity of the hello workflow. Dev and test environments only.
 */
#[ActivityInterface(prefix: 'hello.')]
final readonly class HelloActivity
{
    public function __construct(
        private ActivityMemory $memory,
        private LoggerInterface $logger,
    ) {}

    #[ActivityMethod(name: 'greet')]
    public function greet(GreetingRequest $request): Greeting
    {
        $this->memory->count();
        $attempt = Activity::getInfo()->attempt;
        $this->logger->info('The hello activity runs.', ['attempt' => $attempt]);
        if ($attempt <= $request->failures) {
            throw new RuntimeException(sprintf('The attempt %d of the hello activity fails on request.', $attempt));
        }
        if ($request->seconds > 0) {
            sleep($request->seconds);
        }

        return new Greeting('Hello, ' . $request->name . '!', $attempt, $this->memory->worker, $this->memory->activities, $this->memory->sinceReset);
    }
}
