<?php

declare(strict_types=1);

namespace Fixture\Worker;

use GardenManager\PHPStan\WorkerState;

#[WorkerState(reason: " \t")]
final class BlankReason
{
    public int $count = 0;

    public function record(): void
    {
        ++$this->count;
    }
}
