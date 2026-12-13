<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\HttpFoundation\Response;

final readonly class ControllerWithSystemConnection
{
    public function __construct(
        private SystemConnection $connection,
    ) {}

    public function __invoke(): Response
    {
        return new Response(var_export($this->connection->fetchOne('SELECT 1'), true));
    }
}
