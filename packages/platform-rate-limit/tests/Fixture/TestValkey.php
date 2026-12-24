<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\Tests\Fixture;

use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use LogicException;
use Redis;

/**
 * The Valkey of the integration tests, at PLATFORM_TEST_VALKEY_URL.
 */
final class TestValkey
{
    /**
     * A connection of its own, as another process has.
     */
    public static function connection(): Redis
    {
        return ValkeyConnection::fromUrl(self::url());
    }

    /**
     * The Redis service of an application for a port where nothing listens.
     */
    public static function unreachable(): Redis
    {
        return ValkeyConnection::fromUrl('redis://127.0.0.1:9');
    }

    public static function url(): string
    {
        $url = getenv('PLATFORM_TEST_VALKEY_URL');

        return is_string($url) && '' !== $url ? $url : throw new LogicException('PLATFORM_TEST_VALKEY_URL is not set; the qa container sets it.');
    }
}
