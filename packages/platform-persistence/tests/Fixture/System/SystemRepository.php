<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;

final readonly class SystemRepository
{
    public function __construct(
        public SystemConnection $connection,
    ) {}
}
