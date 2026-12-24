<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Fixture;

use LogicException;
use Redis;
use Symfony\Component\Cache\Adapter\RedisAdapter;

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
     * A lazy connection of Symfony Cache, as the applications make their Redis service, to a port where nothing listens.
     */
    public static function unreachable(): Redis
    {
        $redis = RedisAdapter::createConnection('redis://127.0.0.1:9', ['lazy' => true]);

        return $redis instanceof Redis ? $redis : throw new LogicException('A lazy connection of Symfony Cache is no Redis.');
    }
}
