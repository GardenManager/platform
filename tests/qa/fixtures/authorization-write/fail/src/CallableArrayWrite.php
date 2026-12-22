<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Authz\OpenFgaClient;

final class CallableArrayWrite
{
    /**
     * @return array{OpenFgaClient, string}
     */
    public function writer(OpenFgaClient $openFga): array
    {
        return [$openFga, 'write'];
    }
}
