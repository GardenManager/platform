<?php

declare(strict_types=1);

namespace Fixture\Worker;

use Symfony\Contracts\Service\ResetInterface;

final readonly class MemoizedSetting implements ResetInterface
{
    public function value(string $tenant): string
    {
        static $first = null;

        return $first ??= $tenant;
    }

    public function reset(): void {}
}
