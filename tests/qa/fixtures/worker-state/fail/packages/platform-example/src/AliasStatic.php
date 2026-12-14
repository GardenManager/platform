<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class AliasStatic
{
    public static ?string $tenant = null;

    public function enter(string $tenant): void
    {
        $alias = $this;
        $alias::$tenant ??= $tenant;
    }
}
