<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class History
{
    /** @var list<string> */
    public array $tenants = [];

    public function enter(string $tenant): void
    {
        $this->tenants[] = $tenant;
    }
}
