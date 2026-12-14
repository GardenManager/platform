<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class StaticProperty
{
    public static ?string $tenant = null;

    public function enter(string $tenant): void
    {
        self::$tenant = $tenant;
    }
}
