<?php

declare(strict_types=1);

namespace Fixture\Worker;

use GardenManager\PHPStan\WorkerState;

#[WorkerState(reason: PHP_OS)]
final class UnknownReason
{
    public int $count = 0;

    public function record(): void
    {
        ++$this->count;
    }
}
