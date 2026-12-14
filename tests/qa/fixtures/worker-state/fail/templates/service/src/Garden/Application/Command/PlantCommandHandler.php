<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class PlantCommandHandler
{
    public int $counter = 0;

    public function __invoke(): void
    {
        ++$this->counter;
    }
}
