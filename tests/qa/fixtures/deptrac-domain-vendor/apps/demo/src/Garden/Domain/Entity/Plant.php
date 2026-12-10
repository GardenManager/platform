<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

use Doctrine\DBAL\Connection;
use PDO;
use RedisSentinel;
use Symfony\Component\HttpFoundation\Request;

final class Plant
{
    public static function fromRequest(Request $request): self
    {
        return new self();
    }

    public function store(Connection $connection, PDO $pdo, RedisSentinel $sentinel): void {}
}
