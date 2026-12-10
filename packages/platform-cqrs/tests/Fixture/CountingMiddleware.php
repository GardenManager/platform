<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * Counts transactions in the shared TransactionCounter; DoctrineBundle makes a copy of a middleware per connection.
 */
final readonly class CountingMiddleware implements Middleware
{
    public function __construct(
        private TransactionCounter $counter,
    ) {}

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->counter) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly TransactionCounter $counter)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                return new class (parent::connect($params), $this->counter) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly TransactionCounter $counter)
                    {
                        parent::__construct($connection);
                    }

                    public function beginTransaction(): void
                    {
                        ++$this->counter->begun;
                        parent::beginTransaction();
                    }

                    public function commit(): void
                    {
                        ++$this->counter->committed;
                        parent::commit();
                    }

                    public function rollBack(): void
                    {
                        ++$this->counter->rolledBack;
                        parent::rollBack();
                    }
                };
            }
        };
    }
}
