<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInterface;

#[ActivityInterface('watering.')]
interface WateringContract
{
    public function water(Ulid $plantId): bool;
}
