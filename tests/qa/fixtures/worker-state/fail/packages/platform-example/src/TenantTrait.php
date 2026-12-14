<?php

declare(strict_types=1);

namespace Fixture\Worker;

trait TenantTrait
{
    public string $tenant = '';

    public function enter(string $tenant): void
    {
        $this->tenant = $tenant;
    }
}
