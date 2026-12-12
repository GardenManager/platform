<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\HttpFoundation\Response;

final readonly class ActionWithSystemConnection
{
    public function __invoke(SystemConnection $connection): Response
    {
        return new Response(var_export($connection->fetchOne('SELECT 1'), true));
    }
}
