<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Health\Check;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Health\ReadinessCheck;

final readonly class DatabaseCheck implements ReadinessCheck
{
    public function __construct(
        private Connection $connection,
        private string $name = 'database',
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function check(): void
    {
        $this->connection->executeQuery('SELECT 1')->free();
    }
}
