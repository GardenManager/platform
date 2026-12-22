<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Authz\TupleStore;

final class DynamicWrite
{
    public function grant(TupleStore $tuples): void
    {
        $method = 'write';
        $tuples->{$method}(['role:t1/r1#assignee@user:u1']);
    }
}
