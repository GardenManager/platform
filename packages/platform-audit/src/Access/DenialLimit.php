<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use Psr\Clock\ClockInterface;
use Redis;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

/**
 * Counts the denials of a principal in a tenant per minute in Valkey, under `audit:denials:<principal>:<tenant>:<minute>`,
 * a key that expires a minute after its own.
 */
final readonly class DenialLimit
{
    public const int LIMIT = 10;
    public const int WINDOW = 60;
    public const string KEY_PREFIX = 'audit:denials:';

    public function __construct(
        private Redis $redis,
        private ClockInterface $clock,
    ) {}

    /**
     * Counts one more denial and answers how many the principal had in the tenant in this minute, this one included.
     *
     * @throws RuntimeException when Valkey cannot count, as a lazy connection of Symfony Cache reports a connection it cannot open
     */
    public function count(Principal $principal, Ulid $tenantId): int
    {
        $key = sprintf('%s%s:%s:%d', self::KEY_PREFIX, $principal, $tenantId->toBase32(), intdiv($this->clock->now()->getTimestamp(), self::WINDOW));
        $count = $this->redis->incr($key);
        if (!is_int($count)) {
            throw new RuntimeException('Valkey did not count the denial.');
        }
        if (1 === $count) {
            $this->redis->expire($key, 2 * self::WINDOW);
        }

        return $count;
    }
}
