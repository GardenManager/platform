<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use DateTimeImmutable;
use Generator;
use Symfony\Component\Uid\Ulid;
use Temporal\Workflow\QueryMethod;
use Temporal\Workflow\SignalMethod;
use Temporal\Workflow\UpdateMethod;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

#[WorkflowInterface]
final readonly class WateringWorkflow
{
    /**
     * @return Generator<int, Ulid, mixed, bool>
     */
    #[WorkflowMethod('watering')]
    public function run(Ulid $plantId): Generator
    {
        yield $plantId;

        return true;
    }

    #[SignalMethod]
    public function postpone(DateTimeImmutable $until): void {}

    #[QueryMethod]
    public function minutes(): int
    {
        return 5;
    }

    #[UpdateMethod]
    public function stop(Season $season): Season
    {
        return $season;
    }

    public function describe(string $plant): string
    {
        return $plant;
    }
}
