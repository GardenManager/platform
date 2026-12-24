<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Redis;
use RedisException;
use RuntimeException;
use Symfony\Component\RateLimiter\Exception\ReserveNotSupportedException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\Reservation;

/**
 * A fixed window in one key of Valkey, which begins with its first token and expires with its end. One script counts and
 * reads it, so that concurrent requests of any number of processes need no lock.
 */
final readonly class ValkeyWindow implements LimiterInterface
{
    /** Without tokens it only reads. The expiry of a key that has none is set again. */
    private const string COUNT = <<<'LUA'
        local tokens = tonumber(ARGV[1])
        local count
        if tokens > 0 then
            count = redis.call('INCRBY', KEYS[1], tokens)
        else
            count = tonumber(redis.call('GET', KEYS[1]) or '0')
        end
        local left = redis.call('PTTL', KEYS[1])
        if left == -1 then
            redis.call('PEXPIRE', KEYS[1], ARGV[2])
        end
        if left < 0 then
            left = tonumber(ARGV[2])
        end
        return {count, left}
        LUA;

    /**
     * @param int $seconds the length of the window
     */
    public function __construct(
        private Redis $redis,
        private ClockInterface $clock,
        private string $key,
        private int $limit,
        private int $seconds,
    ) {}

    /**
     * Counts the tokens and answers the window with them.
     *
     * @throws RedisException|InvalidArgumentException|RuntimeException when Valkey does not count
     */
    public function count(int $tokens = 1): WindowCount
    {
        $this->redis->clearLastError();
        $answer = $this->redis->eval(self::COUNT, [$this->key, $tokens, $this->seconds * 1000], 1);
        if (!is_array($answer) || !is_int($count = $answer[0] ?? null) || !is_int($left = $answer[1] ?? null)) {
            throw new RuntimeException('Valkey did not count: ' . ($this->redis->getLastError() ?? 'an unexpected answer'));
        }

        return new WindowCount($count, $this->limit, max(1, (int) ceil($left / 1000)));
    }

    public function consume(int $tokens = 1): RateLimit
    {
        $window = $this->count($tokens);
        $now = DateTimeImmutable::createFromInterface($this->clock->now());
        $end = $now->modify(sprintf('+%d seconds', $window->secondsLeft));
        $remaining = max(0, $this->limit - $window->count);

        return new RateLimit($remaining, $remaining > 0 ? $now : $end, 0 === $tokens || !$window->exceeded(), $this->limit, $end);
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        throw new ReserveNotSupportedException(self::class);
    }

    public function reset(): void
    {
        $this->redis->del($this->key);
    }
}
