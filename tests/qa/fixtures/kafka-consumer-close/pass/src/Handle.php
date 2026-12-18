<?php

declare(strict_types=1);

namespace Fixture\Demo;

final class Handle
{
    public bool $open = true;

    public function close(): void
    {
        $this->open = false;
    }
}
