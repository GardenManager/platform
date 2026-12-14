<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use Redis;
use RuntimeException;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * CacheStorage treats a failed read as a miss and ignores a failed save. Both must stop redemption.
 */
final readonly class BootstrapLimitStorage implements StorageInterface
{
    private const string PREFIX = 'identity:limit:';

    public function __construct(private Redis $redis) {}

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        $this->redis->clearLastError();
        $value = $this->redis->get(self::PREFIX . $limiterStateId);
        if (false === $value && null === $this->redis->getLastError()) {
            return null;
        }

        // @phpstan-ignore classConstant.internalClass (Only a serialized fixed-window state is accepted.)
        $state = is_string($value) ? unserialize($value, ['allowed_classes' => [\Symfony\Component\RateLimiter\Policy\Window::class]]) : null;
        if (!$state instanceof LimiterStateInterface || $state->getId() !== $limiterStateId) {
            throw new RuntimeException('Cannot read the bootstrap limit.');
        }

        return $state;
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $ttl = $limiterState->getExpirationTime();
        if (null === $ttl || true !== $this->redis->setex(self::PREFIX . $limiterState->getId(), $ttl, serialize($limiterState))) {
            throw new RuntimeException('Cannot save the bootstrap limit.');
        }
    }

    public function delete(string $limiterStateId): void
    {
        $this->redis->del(self::PREFIX . $limiterStateId);
    }
}
