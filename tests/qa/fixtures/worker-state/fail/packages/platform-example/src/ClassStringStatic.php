<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class ClassStringStatic
{
    public static ?string $tenant = null;

    public function enter(string $tenant): void
    {
        $type = self::class;
        $type::$tenant ??= $tenant;
    }
}
