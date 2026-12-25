<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Generator;
use Symfony\Component\Uid\Ulid;
use Temporal\Workflow\QueryMethod;
use Temporal\Workflow\SignalMethod;
use Temporal\Workflow\UpdateMethod;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

#[WorkflowInterface]
final readonly class LeakingWorkflow
{
    /**
     * @return Generator<int, Ulid, mixed, mixed>
     */
    #[WorkflowMethod('leaking')]
    public function run(Ulid $plantId): Generator
    {
        return yield $plantId;
    }

    #[SignalMethod]
    public function rename(string $signalled): void {}

    #[QueryMethod]
    public function weight(): float
    {
        return 1.5;
    }

    #[UpdateMethod]
    public function update(mixed $updated): bool
    {
        return null === $updated;
    }
}
