<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use GardenManager\Platform\Persistence\Http\WritableReads;

final readonly class WritableSettings implements WritableReads
{
    public const string ROUTE = 'writable_settings';

    public function includes(string $route): bool
    {
        return self::ROUTE === $route;
    }
}
