<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Http\Problem;
use GardenManager\Platform\Tenancy\TenantContext;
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

    public function asProblem(): Problem
    {
        return Problem::forStatus(404);
    }

    public function plantIn(TenantContext $context): void {}
}
