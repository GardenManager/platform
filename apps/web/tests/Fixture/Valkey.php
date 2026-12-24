<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use LogicException;
use Redis;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The Valkey database of the tests, from REDIS_URL of .env.test.
 */
final class Valkey
{
    public static function connect(): Redis
    {
        $url = $_SERVER['REDIS_URL'] ?? null;
        if (!is_string($url) || '' === $url) {
            throw new LogicException('REDIS_URL is not set; run the tests through make test.');
        }
        $redis = RedisAdapter::createConnection($url);
        if (!$redis instanceof Redis) {
            throw new LogicException('REDIS_URL does not name a single Valkey server.');
        }

        return $redis;
    }

    /**
     * The number that INCR left under the key, 0 without one.
     */
    public static function count(string $key, ?Redis $redis = null): int
    {
        $count = ($redis ?? self::connect())->get($key);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Forgets the last-used tenant of every user.
     */
    public static function forgetLastUsedTenants(): void
    {
        $redis = self::connect();
        $keys = $redis->keys(LastUsedTenant::PREFIX . '*');
        if (is_array($keys) && [] !== $keys) {
            $redis->del($keys);
        }
    }
}
