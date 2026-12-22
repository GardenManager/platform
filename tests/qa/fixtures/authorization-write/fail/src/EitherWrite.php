<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleStore;

final class EitherWrite
{
    public function grant(TupleStore|OpenFgaClient $tuples): void
    {
        $tuples->write(['role:t1/r1#assignee@user:u1']);
    }
}
