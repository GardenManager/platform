<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * A prepared statement of the tenant connection, which also refuses to execute outside a transaction. It implements
 * the interface for the reason TenantTransactionConnection gives.
 */
final readonly class TenantTransactionStatement implements Statement
{
    public function __construct(
        private Statement $wrappedStatement,
        private TenantTransactionConnection $connection,
        private string $sql,
    ) {}

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->wrappedStatement->bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $this->connection->assertInTransaction($this->sql);
        try {
            return $this->wrappedStatement->execute();
        } catch (DriverException $exception) {
            $this->connection->statementFailed();

            throw $exception;
        }
    }
}
