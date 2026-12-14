<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class Memoized
{
    private ?string $tenant = null;

    public function enter(string $tenant): string
    {
        return $this->tenant ??= $tenant;
    }
}
