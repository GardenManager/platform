<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class Plant
{
    public int $size = 0;

    public function grow(): void
    {
        ++$this->size;
    }
}
