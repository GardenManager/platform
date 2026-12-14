<?php

declare(strict_types=1);

namespace Fixture\Worker;

use GardenManager\PHPStan\WorkerState;

#[WorkerState(reason: self::REASON)]
final class Routes
{
    private const string REASON = 'The route names are fixed at build time.';
    private ?string $name = null;

    public function version(): int
    {
        static $version = 1;

        return $version;
    }

    public function name(): string
    {
        return $this->name ??= 'home';
    }
}
