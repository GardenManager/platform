<?php

declare(strict_types=1);

namespace Fixture\Worker;

use Symfony\Contracts\Service\ResetInterface;

final class ResettingService implements ResetInterface
{
    private ?string $tenant = null;

    public function enter(string $tenant): string
    {
        return $this->tenant ??= $tenant;
    }

    public function reset(): void
    {
        $this->tenant = null;
    }
}
