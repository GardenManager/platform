<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;
use stdClass;

/**
 * DBAL looks up a cached result before the driver middleware sees a statement.
 */
#[WorkerState(reason: 'Each DBAL begin replaces the opaque marker at its depth. Markers contain no request or tenant data.')]
final class TenantConnection extends Connection
{
    /** @var array<int, object> */
    private array $markers = [];

    public function beginTransaction(): void
    {
        unset($this->markers[$this->getTransactionNestingLevel() + 1]);
        parent::beginTransaction();
        $this->markers[$this->getTransactionNestingLevel()] = new stdClass();
    }

    public function transactionMarker(int $level): ?object
    {
        return $level <= $this->getTransactionNestingLevel() ? ($this->markers[$level] ?? null) : null;
    }

    public function executeCacheQuery(string $sql, array $params, array $types, QueryCacheProfile $qcp): never
    {
        throw new TenantResultCache('The tenant connection refuses result caching. Run the query without a cache profile.');
    }
}
