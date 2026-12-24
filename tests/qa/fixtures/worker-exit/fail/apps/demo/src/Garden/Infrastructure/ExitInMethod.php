<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class ExitInMethod
{
    public function leave(): never
    {
        exit;
    }
}
