<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence;

use GardenManager\Platform\Persistence\Dbal\TenantConnection;
use GardenManager\Platform\Persistence\Exception\TransactionAlreadyOpen;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The one transaction of a unit of work on the tenant connection: a request, a consumed message, an activity, or
 * what a console command or a test runs in run(). Its settings are those of the TenantContext when it begins; a
 * transaction begun inside it, such as that of an ORM flush, is a savepoint. Work that has to wait for the commit,
 * such as a write to another store, is added with afterCommit().
 *
 * reset() rolls back what a unit of work left open, before the next request of a worker and after each message of a
 * Messenger worker.
 */
final readonly class TenantTransaction implements ResetInterface
{
    public function __construct(
        private TenantConnection $connection,
        private LoggerInterface $logger,
    ) {}

    /**
     * Runs $work in a tenant transaction of its own, which commits when it returns and rolls back when it throws.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work, bool $readOnly = false): mixed
    {
        $this->begin($readOnly);
        try {
            $result = $work();
        } catch (Throwable $exception) {
            $this->rollBack();

            throw $exception;
        }
        $this->commit();

        return $result;
    }

    /**
     * @throws TransactionAlreadyOpen
     */
    public function begin(bool $readOnly = false): void
    {
        if ($this->connection->isTransactionActive()) {
            throw TransactionAlreadyOpen::onTheTenantConnection();
        }
        try {
            $this->connection->beginTransaction();
            if ($readOnly) {
                $this->connection->executeStatement('SET TRANSACTION READ ONLY');
            }
        } catch (Throwable $exception) {
            $this->rollBack();

            throw $exception;
        }
    }

    public function isOpen(): bool
    {
        return $this->connection->isTransactionActive();
    }

    /**
     * Runs $callback once the tenant transaction committed, in a request before its response is sent. A rollback of
     * the transaction, or of the savepoint open now, discards it. A callback that throws is logged as an error and
     * fails nothing, since its transaction committed.
     *
     * @param callable(): void $callback
     *
     * @throws LogicException outside a transaction
     */
    public function afterCommit(callable $callback): void
    {
        $this->connection->afterCommit($callback);
    }

    /**
     * Commits the tenant transaction, then runs the callbacks added with afterCommit(); one with a nested transaction
     * still open is rolled back instead.
     */
    public function commit(): void
    {
        $nested = $this->connection->getTransactionNestingLevel() - 1;
        if (0 !== $nested) {
            $this->rollBack();

            throw new LogicException(-1 === $nested
                ? 'No tenant transaction is open to commit.'
                : sprintf('The tenant transaction still had %d nested transaction(s) open, so it was rolled back.', $nested));
        }
        $this->connection->commit();
        foreach ($this->connection->takeCommitted() as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                $this->logger->error('A callback after the commit of the tenant transaction failed.', ['exception' => $exception]);
            }
        }
    }

    /**
     * Rolls back whatever is open on the tenant connection, nested transactions included; where that fails, it closes
     * the connection, which ends the transaction on the server.
     *
     * @return bool whether a transaction was open
     */
    public function rollBack(): bool
    {
        if (!$this->connection->isTransactionActive()) {
            return false;
        }
        try {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        } catch (Throwable $exception) {
            $this->logger->warning('The rollback on the tenant connection failed; the connection is closed.', ['exception' => $exception]);
            $this->connection->close();
        }

        return true;
    }

    public function reset(): void
    {
        if ($this->rollBack()) {
            $this->logger->warning('A transaction was left open on the tenant connection; it was rolled back.');
        }
    }
}
