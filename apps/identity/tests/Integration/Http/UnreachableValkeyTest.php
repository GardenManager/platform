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

    public function testTheServiceIsNotReadyAndItsCachePoolsShareTheWait(): void
    {
        $_SERVER['LOG_LEVEL'] = 'emergency';
        $kernel = new Kernel('prod', true);
        $kernel->boot();

        try {
            $pool = $kernel->getContainer()->get('cache.app');
            self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
            $this->assertWaitsOnce(static function () use ($kernel, $pool): void {
                foreach (['discovery', 'keys'] as $key) {
                    self::assertFalse($pool->getItem($key)->isHit());
                    self::assertFalse($pool->save($pool->getItem($key)->set('value')));
                }
                self::assertNotReady($kernel);
            });
            $this->assertWaitsOnce(static fn() => self::assertNotReady($kernel));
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
    private function assertWaitsOnce(callable $request): void
    {
        $start = hrtime(true);
        $request();
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertGreaterThan(ValkeyConnection::CONNECT_TIMEOUT * 0.9, $elapsed);
        self::assertLessThan(ValkeyConnection::CONNECT_TIMEOUT + self::WORK, $elapsed);
    }
}
