<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Health\Check;

use GardenManager\Platform\Api\Health\ReadinessCheck;
use Redis;
use RuntimeException;

final readonly class RedisCheck implements ReadinessCheck
{
    public function __construct(
        private Redis $redis,
        private string $name = 'redis',
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function check(): void
    {
        if (false === $this->redis->ping()) {
            throw new RuntimeException('Redis did not answer PING.');
        }
    }
}
