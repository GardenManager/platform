<?php

declare(strict_types=1);

namespace Fixture\Worker;

use Closure;

final class DieInClosure
{
    public function leave(): Closure
    {
        return static function (): never {
            die('Left.');
        };
    }
}
