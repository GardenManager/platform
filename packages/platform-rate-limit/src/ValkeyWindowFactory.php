<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use LogicException;
use Psr\Clock\ClockInterface;
use Redis;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The windows of one limiter, one per key, under `<prefix><limiter>:<key>` in Valkey.
 */
final readonly class ValkeyWindowFactory implements RateLimiterFactoryInterface
{
    public function __construct(
        private Redis $redis,
        private ClockInterface $clock,
        private string $prefix,
        private int $limit,
        private int $seconds,
    ) {}

    public function create(?string $key = null): ValkeyWindow
    {
        if ($this->limit < 1 || $this->seconds < 1) {
            throw new LogicException(sprintf('The limiter "%s" has the limit %d in %d seconds; both are at least 1.', $this->prefix, $this->limit, $this->seconds));
        }

        return new ValkeyWindow($this->redis, $this->clock, $this->prefix . $key, $this->limit, $this->seconds);
    }
}
