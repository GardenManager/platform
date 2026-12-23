<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Concurrency;

use GardenManager\Platform\Api\Concurrency\Versioned;

final readonly class VersionedPlant implements Versioned
{
    public function __construct(
        private int $version,
    ) {}

    public function version(): int
    {
        return $this->version;
    }
}
