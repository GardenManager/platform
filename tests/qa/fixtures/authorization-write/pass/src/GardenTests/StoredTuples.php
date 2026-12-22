<?php

declare(strict_types=1);

namespace GardenManager\Garden\Tests;

use GardenManager\Platform\Authz\OpenFgaClient;

final class StoredTuples
{
    public static function assign(OpenFgaClient $openFga): void
    {
        $openFga->write(['role:t1/r1#assignee@user:u1']);
    }
}
