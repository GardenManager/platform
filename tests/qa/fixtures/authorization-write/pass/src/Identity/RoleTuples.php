<?php

declare(strict_types=1);

namespace GardenManager\Identity;

use GardenManager\Platform\Authz\TupleStore;

final class RoleTuples
{
    public function grant(TupleStore $tuples): void
    {
        $tuples->write(['tenant:t1#can_manage_roles@role:t1/r1#assignee']);
    }
}
