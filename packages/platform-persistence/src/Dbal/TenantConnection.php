<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;
use LogicException;
use stdClass;
use Throwable;

/**
 * DBAL looks up a cached result before the driver middleware sees a statement.
 *
 * It also keeps the callbacks to run after the outermost commit, each with the transaction or savepoint it was added
 * in: releasing a savepoint hands its callbacks to the transaction around it, and a rollback discards them.
 */
#[WorkerState(reason: 'Each DBAL begin replaces the opaque marker at its depth, and the callbacks end with their transaction. Neither holds request or tenant data after it.')]
final class TenantConnection extends Connection
{
    /** @var array<int, object> */
    private array $markers = [];

    /** @var array<int, list<callable(): void>> */
    private array $pending = [];

    /** @var list<callable(): void> */
    private array $committed = [];

    public function beginTransaction(): void
    {
        if (!$this->isTransactionActive()) {
            $this->pending = [];
            $this->committed = [];
        }
        unset($this->markers[$this->getTransactionNestingLevel() + 1]);
        parent::beginTransaction();
        $this->markers[$this->getTransactionNestingLevel()] = new stdClass();
    }

    public function transactionMarker(int $level): ?object
    {
        return $level <= $this->getTransactionNestingLevel() ? ($this->markers[$level] ?? null) : null;
    }

    /**
     * Keeps $callback until the outermost transaction commits; a rollback of the transaction or of the savepoint open
     * now discards it.
     *
     * @param callable(): void $callback
     */
    public function afterCommit(callable $callback): void
    {
        $level = $this->getTransactionNestingLevel();
        if (0 === $level) {
            throw new LogicException('A callback after the commit needs an open transaction on the tenant connection.');
        }
        $this->pending[$level][] = $callback;
    }

    /**
     * The callbacks of the outermost transaction that committed last, which the caller runs; each is given once.
     *
     * @return list<callable(): void>
     */
    public function takeCommitted(): array
    {
        $committed = $this->committed;
        $this->committed = [];

        return $committed;
    }

    public function commit(): void
    {
        $level = $this->getTransactionNestingLevel();
        $callbacks = $this->pending[$level] ?? [];
        unset($this->pending[$level]);
        try {
            parent::commit();
        } catch (Throwable $exception) {
            if (!$this->isTransactionActive()) {
                $this->pending = [];
            }

            throw $exception;
        }
        if ($level > 1) {
            $this->pending[$level - 1] = [...$this->pending[$level - 1] ?? [], ...$callbacks];
        } else {
            $this->committed = $callbacks;
        }
    }

    public function rollBack(): void
    {
        $level = $this->getTransactionNestingLevel();
        foreach (array_keys($this->pending) as $pendingLevel) {
            if ($pendingLevel >= $level) {
                unset($this->pending[$pendingLevel]);
            }
        }
        parent::rollBack();
    }

    public function close(): void
    {
        $this->pending = [];
        $this->committed = [];
        parent::close();
    }

    public function executeCacheQuery(string $sql, array $params, array $types, QueryCacheProfile $qcp): never
    {
        throw new TenantResultCache('The tenant connection refuses result caching. Run the query without a cache profile.');
    }
}
