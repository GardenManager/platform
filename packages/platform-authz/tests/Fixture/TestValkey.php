<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture;

use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use LogicException;
use Redis;
use RedisException;

/**
 * The Valkey of the integration tests, at PLATFORM_TEST_VALKEY_URL.
 */
final class TestValkey
{
    public static function connection(): Redis
    {
        $url = getenv('PLATFORM_TEST_VALKEY_URL');
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_array($parts) || !isset($parts['host'])) {
            throw new LogicException('PLATFORM_TEST_VALKEY_URL is not set; the qa container sets it.');
        }
        $redis = new Redis();
        $redis->connect($parts['host'], $parts['port'] ?? 6379, 1.0);

        return $redis;
    }

    /**
     * The Redis service of the applications for a port where nothing listens.
     */
    public static function unreachableLazily(): Redis
    {
        return ValkeyConnection::fromUrl('redis://127.0.0.1:9');
    }

    /**
     * A connection to a port where nothing listens, whose every command fails.
     */
    public static function unreachable(): Redis
    {
        $redis = new Redis();
        try {
            $redis->connect('127.0.0.1', 9, 0.2);
        } catch (RedisException) {
        }

        return $redis;
    }
}
