<?php

declare(strict_types=1);

namespace GardenManager\Web\BrowserSecurity\Infrastructure\Report;

use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Redis;
use RedisException;

/**
 * Counts the violation reports of the cell per minute in Valkey, under `web:csp-reports:<minute>`, a key that expires a
 * minute after its own.
 */
final readonly class ReportLimit
{
    /** The reports of a minute that the log holds, of every sender together. */
    public const int PER_MINUTE = 60;

    public const string PREFIX = 'web:csp-reports:';
    private const int WINDOW = 60;

    public function __construct(
        private Redis $redis,
        private ClockInterface $clock,
    ) {}

    /**
     * Counts one more report and answers how many this minute has, this one included, or null when Valkey cannot count.
     */
    public function count(): ?int
    {
        $key = self::PREFIX . intdiv($this->clock->now()->getTimestamp(), self::WINDOW);
        try {
            $count = $this->redis->incr($key);
            if (1 === $count) {
                $this->redis->expire($key, 2 * self::WINDOW);
            }
        } catch (RedisException|InvalidArgumentException) {
            // A lazy connection of Symfony Cache reports a server it cannot reach as the latter.
            return null;
        }

        return is_int($count) ? $count : null;
    }
}
