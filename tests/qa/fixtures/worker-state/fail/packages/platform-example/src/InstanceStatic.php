<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class InstanceStatic
{
    public static ?string $tenant = null;

    public function enter(string $tenant): void
    {
        $this::$tenant ??= $tenant;
    }
}
