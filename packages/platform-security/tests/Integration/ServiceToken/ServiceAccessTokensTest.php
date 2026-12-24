<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Integration\ServiceToken;

use GardenManager\Platform\Security\ServiceToken\ServiceAccessTokens;
use GardenManager\Platform\Security\ServiceToken\ServiceTokenStore;
use GardenManager\Platform\Security\ServiceToken\ServiceTokenUnavailable;
use GardenManager\Platform\Security\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Security\Tests\Fixture\ServiceTokens;
use GardenManager\Platform\Security\Tests\Fixture\TestValkey;
use GardenManager\Platform\Security\Tests\Fixture\TokenEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

#[CoversClass(ServiceAccessTokens::class)]
#[CoversClass(ServiceTokenStore::class)]
final class ServiceAccessTokensTest extends TestCase
{
    private Redis $valkey;
    private string $clientId;
    private TokenEndpoint $provider;
    private MockClock $clock;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->valkey = TestValkey::connection();
        $this->clientId = 'service-' . bin2hex(random_bytes(8));
        $this->provider = new TokenEndpoint();
        $this->clock = new MockClock();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->valkey->del($this->store()->name);
    }

    public function testTheTokenIsKeptInMemoryAndSharedThroughValkeyUntilItIsDue(): void
    {
        $first = $this->source();
        self::assertSame(['token-1', 'token-1'], [$first->accessToken(), $first->accessToken()]);
        self::assertSame('token-1', $this->source()->accessToken());

        $this->clock->sleep(269);
        self::assertSame(['token-1', 'token-1'], [$first->accessToken(), $this->source()->accessToken()]);
        self::assertSame(1, $this->provider->requested());

        $this->clock->sleep(1);
        self::assertSame(['token-2', 'token-2'], [$first->accessToken(), $this->source()->accessToken()]);
        self::assertSame(2, $this->provider->requested());
        self::assertSame([], $this->logger->records);
    }

    public function testValkeyHoldsTheTokenEncryptedAndNoLongerThanItLives(): void
    {
        $this->source()->accessToken();
        $name = $this->store()->name;
        $stored = $this->valkey->get($name);

        self::assertIsString($stored);
        self::assertStringNotContainsString('token-1', $stored);
        self::assertStringNotContainsString($this->clientId, $name);
        self::assertGreaterThan(290, $this->valkey->ttl($name));
        self::assertLessThanOrEqual(300, $this->valkey->ttl($name));
    }

    public function testATokenOfAnEarlierSecretIsNotUsed(): void
    {
        $this->source()->accessToken();

        self::assertNull(ServiceTokens::store($this->valkey, $this->clock, $this->clientId, 'another-secret')->load());
        self::assertSame('token-2', ServiceTokens::source($this->valkey, $this->provider, $this->clock, $this->logger, $this->clientId, secret: 'another-secret')->accessToken());
    }

    public function testAnythingElseUnderTheKeyIsNoToken(): void
    {
        foreach (['', 'short', str_repeat('x', 200)] as $value) {
            $this->valkey->set($this->store()->name, $value);
            self::assertNull($this->store()->load());
        }
    }

    public function testWhileTheProviderIsAwayTheEarlierTokenIsUsedAsLongAsACallMayTake(): void
    {
        $source = $this->source();
        $source->accessToken();
        $this->provider->answer = static fn(): MockResponse => new MockResponse('', ['http_code' => 503]);

        $this->clock->sleep(294);
        self::assertSame('token-1', $source->accessToken());
        self::assertSame([['warning', 'The provider issued no access token to the client "' . $this->clientId . '": it answered with status 503. The earlier token is used while it is valid.']], $this->logger->lines());

        $this->clock->sleep(1);
        try {
            $source->accessToken();
            self::fail('An expired token was used.');
        } catch (ServiceTokenUnavailable $exception) {
            self::assertStringNotContainsString(ServiceTokens::SECRET, (string) $exception);
        }
    }

    public function testAfterAFailureAProcessPausesBeforeItAsksAgain(): void
    {
        $this->provider->answer = static fn(): MockResponse => new MockResponse('', ['http_code' => 503]);
        $source = $this->source();
        $failures = [];
        for ($call = 0; $call < 3; ++$call) {
            try {
                $source->accessToken();
                self::fail('A token came from nowhere.');
            } catch (ServiceTokenUnavailable $exception) {
                $failures[] = $exception;
            }
        }
        self::assertSame(1, $this->provider->requested());
        self::assertCount(1, array_unique(array_map(static fn(ServiceTokenUnavailable $failure): string => $failure->getMessage(), $failures)));
        self::assertCount(3, array_unique(array_map(spl_object_id(...), $failures)), 'A later call got the exception of an earlier one, with its trace.');

        $this->provider->answer = null;
        $this->clock->sleep(4);
        $this->expectOneFailure($source);
        $this->clock->sleep(1);
        self::assertSame('token-2', $source->accessToken());
    }

    public function testAPausedProcessTakesTheTokenThatAnotherOneGot(): void
    {
        $this->provider->answer = static fn(): MockResponse => new MockResponse('', ['http_code' => 503]);
        $source = $this->source();
        $this->expectOneFailure($source);

        $this->provider->answer = null;
        self::assertSame(['token-2', 'token-2'], [$this->source()->accessToken(), $source->accessToken()]);
    }

    public function testAProcessDoesNotWaitForAnotherForever(): void
    {
        $lock = new LockFactory(new RedisStore($this->valkey))->createLock($this->store()->name . ':lock', 10);
        self::assertTrue($lock->acquire());
        try {
            $this->source(lockTimeout: 0.1)->accessToken();
            self::fail('The process did not wait for the lock.');
        } catch (ServiceTokenUnavailable $exception) {
            self::assertSame('Another process did not get the access token of the client "' . $this->clientId . '" within 0.1 s.', $exception->getMessage());
        } finally {
            $lock->release();
        }

        self::assertSame(0, $this->provider->requested());
        self::assertSame('token-1', $this->source()->accessToken());
    }

    public function testWithoutValkeyEachProcessAsksForATokenOfItsOwnAndKeepsIt(): void
    {
        $source = $this->source(TestValkey::unreachable());

        self::assertSame(['token-1', 'token-1'], [$source->accessToken(), $source->accessToken()]);
        self::assertSame('token-2', $this->source(TestValkey::unreachable())->accessToken());
        self::assertNotSame([], $this->logger->lines());
        foreach ($this->logger->lines() as [$level, $message]) {
            self::assertSame('warning', $level);
            self::assertStringNotContainsString('token-', $message);
            self::assertStringNotContainsString(ServiceTokens::SECRET, $message);
        }
    }

    private function expectOneFailure(ServiceAccessTokens $source): void
    {
        $requested = $this->provider->requested();
        try {
            $source->accessToken();
            self::fail('A token came from nowhere.');
        } catch (ServiceTokenUnavailable) {
            self::assertLessThanOrEqual(1, $this->provider->requested() - $requested);
        }
    }

    private function source(?Redis $redis = null, float $lockTimeout = 6.0): ServiceAccessTokens
    {
        return ServiceTokens::source($redis ?? $this->valkey, $this->provider, $this->clock, $this->logger, $this->clientId, $lockTimeout);
    }

    private function store(): ServiceTokenStore
    {
        return ServiceTokens::store($this->valkey, $this->clock, $this->clientId);
    }
}
