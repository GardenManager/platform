<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\Dbal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Override;
use SensitiveParameter;

/**
 * A driver whose connections fail to roll back.
 */
final readonly class FailingRollBackMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            #[Override]
            public function connect(#[SensitiveParameter] array $params): Driver\Connection
            {
                return new FailingRollBackConnection(parent::connect($params));
            }
        };
    }
}
