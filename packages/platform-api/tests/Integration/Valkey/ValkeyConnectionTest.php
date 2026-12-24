<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Integration\Valkey;

use ArrayIterator;
use Closure;
use GardenManager\Platform\Api\Testing\UnansweringServer;
use GardenManager\Platform\Api\Tests\Fixture\Valkey\StandInValkey;
use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ServicesResetter;
use Throwable;

#[CoversClass(ValkeyConnection::class)]
#[CoversClass(UnansweringServer::class)]
final class ValkeyConnectionTest extends TestCase
{
    /** Seconds a call that waits for nothing may take on a busy machine. */
    private const float AT_ONCE = 0.4;

    private ?UnansweringServer $unanswering = null;
    private ?StandInValkey $valkey = null;

    protected function tearDown(): void
    {
        $this->unanswering?->stop();
        $this->valkey?->stop();
    }

    public function testAServerThatDropsPacketsCostsARequestOneConnectTimeout(): void
    {
        $redis = ValkeyConnection::fromUrl($this->dropping()->redisUrl());

        self::assertWaits(ValkeyConnection::CONNECT_TIMEOUT, InvalidArgumentException::class, static fn() => $redis->get('key'));
        self::assertWaits(0, InvalidArgumentException::class, static fn() => $redis->get('key'));
        self::assertWaits(0, InvalidArgumentException::class, static fn() => $redis->ping());

        self::endRequest($redis);
        self::assertWaits(ValkeyConnection::CONNECT_TIMEOUT, InvalidArgumentException::class, static fn() => $redis->get('key'));
    }

    public function testAServerThatDoesNotAnswerCostsARequestOneReadTimeout(): void
    {
        $this->unanswering = UnansweringServer::silent();
        $redis = ValkeyConnection::fromUrl($this->unanswering->redisUrl());

        self::assertWaits(ValkeyConnection::READ_TIMEOUT, InvalidArgumentException::class, static fn() => $redis->get('key'));
        self::assertWaits(0, InvalidArgumentException::class, static fn() => $redis->get('key'));
    }

    public function testALateAnswerReachesNoLaterRequest(): void
    {
        $this->valkey = StandInValkey::onFreePort();
        $redis = ValkeyConnection::fromUrl('redis://127.0.0.1:' . $this->valkey->port);
        $first = $redis->get('key');

        self::assertWaits(ValkeyConnection::READ_TIMEOUT, RedisException::class, static fn() => $redis->get(StandInValkey::LATE));
        self::assertWaits(0, InvalidArgumentException::class, static fn() => $redis->get('key'));
        usleep(500_000);
        self::endRequest($redis);

        $next = $redis->get('key');
        self::assertIsString($next);
        self::assertNotSame(StandInValkey::LATE, $next);
        self::assertNotSame($first, $next);
    }

    public function testAProcessWithoutResetTriesAgainAfterThePause(): void
    {
        $redis = ValkeyConnection::fromUrl($this->dropping()->redisUrl(), 1.0);

        self::assertWaits(ValkeyConnection::CONNECT_TIMEOUT, InvalidArgumentException::class, static fn() => $redis->get('key'));
        self::assertWaits(0, InvalidArgumentException::class, static fn() => $redis->get('key'));
        usleep(1_000_000);
        self::assertWaits(ValkeyConnection::CONNECT_TIMEOUT, InvalidArgumentException::class, static fn() => $redis->get('key'));
    }

    public function testTheUrlMaySetOtherTimeouts(): void
    {
        $redis = ValkeyConnection::fromUrl($this->dropping()->redisUrl() . '?timeout=1.5');

        self::assertWaits(1.5, InvalidArgumentException::class, static fn() => $redis->get('key'));
    }

    public function testAConnectionThatWorksOutlivesTheRequest(): void
    {
        $this->valkey = StandInValkey::onFreePort();
        $redis = ValkeyConnection::fromUrl('redis://127.0.0.1:' . $this->valkey->port);

        $connection = $redis->get('key');
        self::endRequest($redis);

        self::assertIsString($connection);
        self::assertSame($connection, $redis->get('key'));
    }

    public function testAnOpenConnectionThatDiesCostsTheRequestOneConnectTimeoutAndTheNextOneUsesTheServerThatIsBack(): void
    {
        $this->valkey = StandInValkey::onFreePort();
        $redis = ValkeyConnection::fromUrl('redis://127.0.0.1:' . $this->valkey->port);
        $redis->get('key');

        $this->valkey->stop();
        $this->unanswering = UnansweringServer::droppingConnects($this->valkey->port);
        self::assertWaits(ValkeyConnection::CONNECT_TIMEOUT, RedisException::class, static fn() => $redis->get('key'));
        self::assertWaits(0, InvalidArgumentException::class, static fn() => $redis->get('key'));

        $this->unanswering->stop();
        $this->valkey->start();
        self::endRequest($redis);
        self::assertIsString($redis->get('key'));
    }

    public function testAServerThatRestartedBetweenTwoRequestsFailsNone(): void
    {
        $this->valkey = StandInValkey::onFreePort();
        $redis = ValkeyConnection::fromUrl('redis://127.0.0.1:' . $this->valkey->port);
        $redis->get('key');

        $this->valkey->stop();
        $this->valkey->start();
        self::endRequest($redis);

        self::assertIsString($redis->get('key'));
    }

    /**
     * Resets the connection as the kernel does before the next request of a worker.
     */
    private static function endRequest(Redis $redis): void
    {
        new ServicesResetter(new ArrayIterator(['Redis' => $redis]), ['Redis' => ['reset']])->reset();
    }

    private function dropping(): UnansweringServer
    {
        return $this->unanswering = UnansweringServer::droppingConnects();
    }

    /**
     * @param class-string<Throwable> $failure
     * @param Closure(): mixed        $call
     */
    private static function assertWaits(float $seconds, string $failure, Closure $call): void
    {
        $start = hrtime(true);
        $thrown = null;
        try {
            $call();
        } catch (Throwable $exception) {
            $thrown = $exception;
        }
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertInstanceOf($failure, $thrown);
        self::assertGreaterThanOrEqual($seconds * 0.9, $elapsed);
        self::assertLessThan($seconds + self::AT_ONCE, $elapsed);
    }
}
