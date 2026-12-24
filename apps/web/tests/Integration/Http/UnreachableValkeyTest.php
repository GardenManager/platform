<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Api\Testing\UnansweringServer;
use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Web\Authentication\Infrastructure\Security\CountFailedCallbacks;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginMetrics;
use GardenManager\Web\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A request waits for a Valkey that drops every packet once, however often it needs it.
 */
#[CoversClass(CountFailedCallbacks::class)]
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
        // Production writes its log lines to the standard output.
        $_SERVER['LOG_LEVEL'] = 'emergency';
        $this->boot($this->server->redisUrl());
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

    public function testEachReadinessCheckFailsAfterOneConnectTimeout(): void
    {
        for ($request = 0; $request < 2; ++$request) {
            $start = hrtime(true);
            $status = $this->statusOf(Request::create('/health/ready'));

            self::assertWaited(ValkeyConnection::CONNECT_TIMEOUT, $start);
            self::assertSame(503, $status);
        }
    }

    public function testTheCachePoolsShareTheWait(): void
    {
        // Two waits of this length take longer than one and WORK.
        $this->kernel->shutdown();
        $this->boot($this->server->redisUrl() . '?timeout=2');
        $pool = $this->kernel->getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        $start = hrtime(true);
        self::assertFalse($pool->getItem('key')->isHit());
        self::assertFalse($pool->save($pool->getItem('key')->set('value')));
        self::assertSame(503, $this->statusOf(Request::create('/health/ready')));

        self::assertWaited(2.0, $start);
    }

    public function testAPageOfASessionFailsAfterOneConnectTimeout(): void
    {
        $request = Request::create('https://app.gm.localtest.me/', cookies: ['__Host-gm_session' => bin2hex(random_bytes(16))]);

        $start = hrtime(true);
        $status = $this->statusOf($request);

        self::assertWaited(ValkeyConnection::CONNECT_TIMEOUT, $start);
        self::assertSame(500, $status);
    }

    public function testACallbackOfTheProviderIsCountedOnceAsAnInternalError(): void
    {
        $request = Request::create(
            'https://app.gm.localtest.me/oidc/callback?' . http_build_query(['code' => 'the-code', 'state' => 'the-state']),
            cookies: ['__Host-gm_session' => bin2hex(random_bytes(16))],
        );
        $metrics = RecordedMetrics::startInRequestWorker();
        try {
            $status = $this->statusOf($request);
            $points = $metrics->points(LoginMetrics::FAILURES);
        } finally {
            $metrics->stop();
        }

        self::assertSame(500, $status);
        self::assertSame([['value' => 1, 'attributes' => ['reason' => 'internal-error']]], $points);
    }

    private function statusOf(Request $request): int
    {
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response->getStatusCode();
    }

    private function boot(string $url): void
    {
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $url;
        // In debug mode the kernel notices a changed configuration.
        $this->kernel = new Kernel('prod', true);
        $this->kernel->boot();
    }

    private static function assertWaited(float $seconds, float|int $start): void
    {
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertGreaterThan($seconds * 0.9, $elapsed);
        self::assertLessThan($seconds + self::WORK, $elapsed);
    }
}
