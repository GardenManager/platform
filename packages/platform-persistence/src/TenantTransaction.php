<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\Exception\TransactionAlreadyOpen;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The one transaction of a unit of work on the tenant connection: a request, a consumed message, an activity, or
 * what a console command or a test runs in run(). Its settings are those of the TenantContext when it begins; a
 * transaction begun inside it, such as that of an ORM flush, is a savepoint.
 *
 * reset() rolls back what a unit of work left open, before the next request of a worker and after each message of a
 * Messenger worker.
 */
final readonly class TenantTransaction implements ResetInterface
{
    public function __construct(
        private Connection $connection,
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
     * Commits the tenant transaction; one with a nested transaction still open is rolled back instead.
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
