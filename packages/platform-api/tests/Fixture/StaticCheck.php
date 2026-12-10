<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture;

use GardenManager\Platform\Api\Health\ReadinessCheck;
use RuntimeException;

final class StaticCheck implements ReadinessCheck
{
    public function __construct(
        private readonly string $name,
        public bool $passes = true,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function check(): void
    {
        if (!$this->passes) {
            throw new RuntimeException($this->name . ' is down.');
        }
    }
}
