<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Kernel;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Api\Testing\UnansweringServer;
use GardenManager\Platform\Api\Valkey\ValkeyConnection;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * A request waits for a Valkey that drops every packet once, however often it needs it.
 */
#[CoversClass(ValkeyConnection::class)]
final class UnreachableValkeyTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    /** Seconds a request may take besides its wait for Valkey, with a cold cache. */
    private const float WORK = 1.5;

    private mixed $url;
    private UnansweringServer $server;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->url = $_SERVER['REDIS_URL'] ?? null;
        $this->server = UnansweringServer::droppingConnects();
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $this->server->redisUrl();
        $this->client = self::createClient();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $this->url;
        $this->server->stop();
        parent::tearDown();
    }

    public function testAPermissionIsCheckedWithHigherConsistencyAndAWarning(): void
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener']);
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($token), name: 'North plots');

        $this->assertWaitsOnce(function () use ($tenant, $token): void {
            self::call($this->client, 'GET', '/v1/tenants/' . $tenant, $token);
        });

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['HIGHER_CONSISTENCY'], array_column(self::openFgaChecks(), 'consistency'));
        self::assertStringContainsString('ask for higher consistency', implode("\n", CapturedLog::messages('warning')));
    }

    public function testTheRateLimiterRefuses(): void
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener']);

        $this->assertWaitsOnce(function () use ($token): void {
            self::call($this->client, 'POST', '/v1/me/redeem-bootstrap-token', $token, ['token' => bin2hex(random_bytes(32))]);
        });

        self::assertResponseStatusCodeSame(503);
    }

    public function testEachReadinessCheckFailsAfterOneConnectTimeout(): void
    {
        $this->inProduction($this->server->redisUrl(), function (Kernel $kernel): void {
            $this->assertWaitsOnce(static fn() => self::assertNotReady($kernel));
            $this->assertWaitsOnce(static fn() => self::assertNotReady($kernel));
        });
    }

    public function testTheCachePoolsShareTheWait(): void
    {
        // Two waits of this length take longer than one and WORK.
        $this->inProduction($this->server->redisUrl() . '?timeout=2', function (Kernel $kernel): void {
            $pool = $kernel->getContainer()->get('cache.app');
            self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
            $this->assertWaitsOnce(static function () use ($kernel, $pool): void {
                self::assertFalse($pool->getItem('key')->isHit());
                self::assertFalse($pool->save($pool->getItem('key')->set('value')));
                self::assertNotReady($kernel);
            }, 2.0);
        });
    }

    /**
     * @param callable(Kernel): void $test
     */
    private function inProduction(string $url, callable $test): void
    {
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = $url;
        // Production writes its log lines to the standard output.
        $_SERVER['LOG_LEVEL'] = 'emergency';
        // In debug mode the kernel notices a changed configuration.
        $kernel = new Kernel('prod', true);
        $kernel->boot();
        try {
            $test($kernel);
        } finally {
            unset($_SERVER['LOG_LEVEL']);
            $kernel->shutdown();
        }
    }

    private static function assertNotReady(Kernel $kernel): void
    {
        $request = Request::create('/health/ready');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        self::assertSame(503, $response->getStatusCode());
    }

    /**
     * @param callable(): void $request
     */
    private function assertWaitsOnce(callable $request, float $seconds = ValkeyConnection::CONNECT_TIMEOUT): void
    {
        $start = hrtime(true);
        $request();
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertGreaterThan($seconds * 0.9, $elapsed);
        self::assertLessThan($seconds + self::WORK, $elapsed);
    }
}
