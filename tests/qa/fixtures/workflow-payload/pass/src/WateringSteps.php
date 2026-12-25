<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

#[ActivityInterface('watering.')]
final readonly class WateringSteps
{
    public function __construct(private string $valve) {}

    #[ActivityMethod('open')]
    public function open(Ulid $plantId, UuidV5 $gardenerId, ?Season $season): bool
    {
        return $this->isOpen($plantId->uid . $gardenerId->uid . $season?->value);
    }

    #[ActivityMethod('close')]
    public function close(Watering $watering): Ulid
    {
        return $watering->plantId;
    }

    private function isOpen(string $position): bool
    {
        return $this->valve === $position;
    }
}
