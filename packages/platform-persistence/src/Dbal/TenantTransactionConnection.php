<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\Exception\StatementOutsideTransaction;
use GardenManager\Platform\Persistence\TransactionSetting;

/**
 * Makes the transaction-local settings in one SELECT right after BEGIN, and refuses a statement while no transaction
 * is open. DBAL turns nested transactions into savepoints, so BEGIN, COMMIT and ROLLBACK here are the outermost ones.
 * A statement that fails aborts the transaction until a ROLLBACK TO SAVEPOINT, and the commit of an aborted
 * transaction rolls back and throws.
 *
 * It implements the interface instead of extending AbstractConnectionMiddleware: the Doctrine instrumentation of
 * OpenTelemetry records a span for every method of a Driver\Connection on the call stack, the parent's included.
 */
#[WorkerState(reason: 'Transaction flags belong to the driver connection and are initialized at every BEGIN.')]
final class TenantTransactionConnection implements Connection
{
    private bool $inTransaction = false;
    private bool $aborted = false;

    /**
     * @param iterable<TransactionSetting> $settings
     */
    public function __construct(
        private readonly Connection $wrappedConnection,
        private readonly iterable $settings,
        private readonly TransactionGuard $guard,
    ) {}

    /**
     * A failed setting leaves the transaction open, as DBAL counts it, for the caller to roll back.
     */
    public function beginTransaction(): void
    {
        $this->wrappedConnection->beginTransaction();
        $this->inTransaction = true;
        $this->aborted = false;

        $calls = [];
        $values = [];
        foreach ($this->settings as $setting) {
            $calls[] = 'set_config(?, ?, true)';
            array_push($values, $setting->name(), $setting->value());
        }
        if ([] === $calls) {
            return;
        }
        $statement = $this->wrappedConnection->prepare('SELECT ' . implode(', ', $calls));
        foreach ($values as $position => $value) {
            $statement->bindValue($position + 1, $value, ParameterType::STRING);
        }
        $statement->execute()->free();
    }

    /**
     * @throws AbortedTransaction
     */
    public function commit(): void
    {
        try {
            if ($this->aborted) {
                $this->wrappedConnection->rollBack();

                throw AbortedTransaction::atCommit();
            }
            $this->wrappedConnection->commit();
        } finally {
            $this->inTransaction = false;
            $this->aborted = false;
        }
    }

    public function rollBack(): void
    {
        try {
            $this->wrappedConnection->rollBack();
        } finally {
            $this->inTransaction = false;
            $this->aborted = false;
        }
    }

    public function prepare(string $sql): Statement
    {
        $this->assertInTransaction($sql);

        return new TenantTransactionStatement($this->wrappedConnection->prepare($sql), $this, $sql);
    }

    public function query(string $sql): Result
    {
        $this->assertInTransaction($sql);
        try {
            return $this->wrappedConnection->query($sql);
        } catch (DriverException $exception) {
            $this->statementFailed();

            throw $exception;
        }
    }

    public function exec(string $sql): int|string
    {
        $this->assertInTransaction($sql);
        try {
            $affected = $this->wrappedConnection->exec($sql);
        } catch (DriverException $exception) {
            $this->statementFailed();

            throw $exception;
        }
        if (1 === preg_match('/^\s*ROLLBACK\s+TO\b/i', $sql)) {
            $this->aborted = false;
        }

        return $affected;
    }

    public function lastInsertId(): int|string
    {
        $this->assertInTransaction('SELECT lastval()');

        return $this->wrappedConnection->lastInsertId();
    }

    public function quote(string $value): string
    {
        return $this->wrappedConnection->quote($value);
    }

    public function getServerVersion(): string
    {
        return $this->wrappedConnection->getServerVersion();
    }

    public function getNativeConnection(): mixed
    {
        return $this->wrappedConnection->getNativeConnection();
    }

    public function statementFailed(): void
    {
        $this->aborted = $this->inTransaction;
    }

    /**
     * @throws StatementOutsideTransaction
     */
    public function assertInTransaction(string $sql): void
    {
        if (!$this->inTransaction && $this->guard->refusesStatementsOutsideTransactions()) {
            throw StatementOutsideTransaction::refused($sql);
        }
    }
}
