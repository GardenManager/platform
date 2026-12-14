<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;

/**
 * DBAL looks up a cached result before the driver middleware sees a statement.
 */
final class TenantConnection extends Connection
{
    public function executeCacheQuery(string $sql, array $params, array $types, QueryCacheProfile $qcp): never
    {
        throw new TenantResultCache('The tenant connection refuses result caching. Run the query without a cache profile.');
    }
}
