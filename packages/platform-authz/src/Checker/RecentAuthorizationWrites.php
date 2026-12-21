<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * Where code that wrote authorization tuples for a principal says so, right after the write: for
 * ConsistencyPolicy::OWN_WRITE_WINDOW seconds every check of that principal, in any worker or service of the cell,
 * reads the datastore of OpenFGA, and the answers this request remembered for it are forgotten.
 */
final readonly class RecentAuthorizationWrites
{
    public function __construct(
        private ConsistencyPolicy $policy,
        private CheckMemo $memo,
    ) {}

    public function record(Principal $principal): void
    {
        $this->policy->written($principal);
        $this->memo->forget((string) $principal);
    }
}
