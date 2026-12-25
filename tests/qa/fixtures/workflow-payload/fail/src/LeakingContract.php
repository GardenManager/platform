<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Temporal\Activity\ActivityInterface;

#[ActivityInterface('contract.')]
interface LeakingContract
{
    public function notify(string $contracted): bool;
}
