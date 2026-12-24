<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Api\Testing\UnansweringServer;
use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use GardenManager\Web\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A request waits for a Valkey that drops every packet once, however often it needs it.
 */
#[CoversClass(ValkeyConnection::class)]
final class UnreachableValkeyTest extends TestCase
{
    /** Seconds a request may take besides its wait for Valkey, with a cold cache. */
    private const float WORK = 1.5;

    private mixed $url;
    private UnansweringServer $server;
    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->url = $_SERVER['REDIS_URL'] ?? null;
        $this->server = UnansweringServer::droppingConnects();
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $this->server->redisUrl();
        // Production writes its log lines to the standard output. In debug mode the kernel notices a changed configuration.
        $_SERVER['LOG_LEVEL'] = 'emergency';
        $this->kernel = new Kernel('prod', true);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        unset($_SERVER['LOG_LEVEL']);
        if (null === $this->url) {
            unset($_SERVER['REDIS_URL'], $_ENV['REDIS_URL']);
        } else {
            $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $this->url;
        }
        $this->server->stop();
    }

    public function testTheServiceIsNotReadyAndItsCachePoolsShareTheWait(): void
    {
        $pool = $this->kernel->getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        $start = hrtime(true);
        foreach (['discovery', 'keys'] as $key) {
            self::assertFalse($pool->getItem($key)->isHit());
            self::assertFalse($pool->save($pool->getItem($key)->set('value')));
        }
        $status = $this->statusOf(Request::create('/health/ready'));

        self::assertWaitedOnce($start);
        self::assertSame(503, $status);

        $start = hrtime(true);
        $this->statusOf(Request::create('/health/ready'));
        self::assertWaitedOnce($start);
    }

    public function testAPageOfASessionFailsAfterOneConnectTimeout(): void
    {
        $request = Request::create('https://app.gm.localtest.me/', cookies: ['__Host-gm_session' => bin2hex(random_bytes(16))]);

        $start = hrtime(true);
        $status = $this->statusOf($request);

        self::assertWaitedOnce($start);
        self::assertSame(500, $status);
    }

    private function statusOf(Request $request): int
    {
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response->getStatusCode();
    }

    private static function assertWaitedOnce(float|int $start): void
    {
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertGreaterThan(ValkeyConnection::CONNECT_TIMEOUT * 0.9, $elapsed);
        self::assertLessThan(ValkeyConnection::CONNECT_TIMEOUT + self::WORK, $elapsed);
    }
}
