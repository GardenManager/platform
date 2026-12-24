<?php

declare(strict_types=1);

namespace Fixture\Worker;

use Closure;

final class ExitCallable
{
    public function leave(): Closure
    {
        return exit(...);
    }
}
