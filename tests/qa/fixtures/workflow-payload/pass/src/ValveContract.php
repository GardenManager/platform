<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInterface;

#[ActivityInterface('valve.')]
interface ValveContract
{
    public function turn(Ulid $valveId): bool;
}
