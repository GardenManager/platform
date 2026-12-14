<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class AliasWrite
{
    public ?string $tenant = null;

    public function enter(string $tenant): void
    {
        $service = $this;
        $service->tenant = $tenant;
    }
}
