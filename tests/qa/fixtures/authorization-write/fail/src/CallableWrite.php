<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Closure;
use GardenManager\Platform\Authz\TupleStore;

final class CallableWrite
{
    public function writer(TupleStore $tuples): Closure
    {
        return $tuples->write(...);
    }
}
