<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class DumpAndDie
{
    public function leave(): never
    {
        dd('Left.');
    }
}
