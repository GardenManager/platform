<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

/**
 * The consistency preference of a query. MinimizeLatency may answer from the caches of OpenFGA, up to their TTL after
 * a write; HigherConsistency reads the datastore and stores its answer in those caches.
 */
enum Consistency: string
{
    case MinimizeLatency = 'MINIMIZE_LATENCY';
    case HigherConsistency = 'HIGHER_CONSISTENCY';
}
