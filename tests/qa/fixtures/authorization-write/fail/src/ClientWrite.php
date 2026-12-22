<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Authz\OpenFgaClient;

final class ClientWrite
{
    public function __construct(private readonly ?OpenFgaClient $openFga) {}

    public function grant(): void
    {
        $this->openFga?->write(['role:t1/r1#assignee@user:u1']);
    }
}
