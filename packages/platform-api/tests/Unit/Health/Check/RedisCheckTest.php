<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Health\Check;

use GardenManager\Platform\Api\Health\Check\RedisCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;

#[CoversClass(RedisCheck::class)]
final class RedisCheckTest extends TestCase
{
    public function testPassesWhenRedisAnswersPing(): void
    {
        $redis = $this->createMock(Redis::class);
        $redis->expects($this->once())->method('ping')->willReturn(true);

        new RedisCheck($redis)->check();
    }

    public function testFailsWhenPingFails(): void
    {
        $redis = self::createStub(Redis::class);
        $redis->method('ping')->willReturn(false);

        $this->expectException(RuntimeException::class);
        new RedisCheck($redis, 'valkey')->check();
    }
}
