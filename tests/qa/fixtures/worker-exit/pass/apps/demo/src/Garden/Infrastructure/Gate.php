<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class Gate
{
    public function exit(): string
    {
        return 'exit';
    }

    public function leave(): string
    {
        return $this->exit();
    }
}
