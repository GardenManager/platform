<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\LoginExpired;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshGrant;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshUnavailable;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\Services;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Redis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

/**
 * One request at a time, against StubOidcProvider and the token store in Valkey; ConcurrentRefreshTest races several.
 */
#[CoversClass(SessionTokens::class)]
#[CoversClass(LoginExpired::class)]
#[CoversClass(RefreshUnavailable::class)]
final class SessionTokensTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Services;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const int MAX_AGE = 43_200;
    private const float LOCK_TIMEOUT = 0.2;

    private Redis $redis;
    private TokenStore $store;
    private LockFactory $locks;
    private Request $request;
    private SessionTokens $tokens;
    private string $sessionId;
    private int $now;

    protected function setUp(): void
    {
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        $this->redis = Valkey::connect();
        $this->store = self::service(TokenStore::class);
        $this->locks = new LockFactory(new RedisStore($this->redis));
        $this->request = new Request();
        $requests = new RequestStack([$this->request]);
        $this->sessionId = bin2hex(random_bytes(16));
        $this->now = time();
        $this->tokens = new SessionTokens(
            $this->store,
            self::service(RefreshGrant::class),
            $this->locks,
            $requests,
            self::mockTime('@' . $this->now),
            new NullLogger(),
            self::MAX_AGE,
            self::LOCK_TIMEOUT,
        );
    }

    protected function tearDown(): void
    {
        $this->redis->del(TokenStore::PREFIX . $this->sessionId, $this->lockName());
        parent::tearDown();
    }

    public function testASessionWithoutTokensHasNone(): void
    {
        self::assertNull($this->tokens->of($this->sessionId));
    }

    #[TestWith([SessionTokens::LEEWAY + 1])]
    #[TestWith([null])]
    public function testATokenThatIsNotAboutToExpireIsNotRefreshed(?int $expiresIn): void
    {
        $stored = $this->store($expiresIn);

        self::assertEquals($stored, $this->tokens->of($this->sessionId));
        self::assertSame(0, StubOidcProvider::acceptedRefreshes());
        self::assertFalse($this->request->attributes->has(SessionTokens::REFRESHED));
    }

    #[TestWith([SessionTokens::LEEWAY])]
    #[TestWith([-3000])]
    public function testAnExpiringTokenIsRefreshedOnceAndTheRotatedTokensAreStored(int $expiresIn): void
    {
        $stored = $this->store($expiresIn, loggedInAgo: 600);

        $refreshed = $this->tokens->of($this->sessionId);

        $issued = StubOidcProvider::lastIssued();
        self::assertEquals(new OidcTokens($issued['access_token'], $issued['id_token'], $issued['refresh_token'], $this->now + 300, $stored->loggedInAt), $refreshed);
        self::assertEquals($refreshed, $this->store->load($this->sessionId));
        self::assertSame(['client_id' => 'web', 'grant_type' => 'refresh_token', 'refresh_token' => $stored->refreshToken], StubOidcProvider::lastTokenRequest());
        self::assertTrue($this->request->attributes->get(SessionTokens::REFRESHED));
        self::assertSame(0, $this->redis->exists($this->lockName()), 'the lock is released');

        self::assertEquals($refreshed, $this->tokens->of($this->sessionId));
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
    }

    public function testAProviderThatDoesNotRotateKeepsTheRefreshAndIdToken(): void
    {
        $stored = $this->store(0);
        StubOidcProvider::answerRefresh(static fn(): MockResponse => new MockResponse('{"access_token":"new","token_type":"Bearer","expires_in":300}', ['response_headers' => ['Content-Type' => 'application/json']]));

        self::assertEquals(
            new OidcTokens('new', $stored->idToken, $stored->refreshToken, $this->now + 300, $stored->loggedInAt),
            $this->tokens->of($this->sessionId),
        );
    }

    public function testARequestThatDoesNotGetTheLockInTimeUsesTheTokenWhileItIsValid(): void
    {
        $stored = $this->store(SessionTokens::LAST_USE + 1);
        $lock = $this->locks->createLock($this->lockName(), 30);
        self::assertTrue($lock->acquire());

        $start = hrtime(true);
        self::assertEquals($stored, $this->tokens->of($this->sessionId));

        self::assertGreaterThanOrEqual(self::LOCK_TIMEOUT, (hrtime(true) - $start) / 1e9);
        self::assertSame(0, StubOidcProvider::acceptedRefreshes());
        self::assertTrue($lock->isAcquired(), 'the lock of the other request stays');
    }

    public function testARequestThatDoesNotGetTheLockInTimeFailsOnceTheTokenExpired(): void
    {
        $stored = $this->store(SessionTokens::LAST_USE);
        $lock = $this->locks->createLock($this->lockName(), 30);
        self::assertTrue($lock->acquire());

        try {
            $this->tokens->of($this->sessionId);
            self::fail('An expired token was used.');
        } catch (RefreshUnavailable) {
        }

        self::assertEquals($stored, $this->store->load($this->sessionId));
        self::assertSame(0, StubOidcProvider::acceptedRefreshes());
    }

    public function testALockThatItsHolderNeverReleasedExpires(): void
    {
        $this->store(0);
        self::assertTrue($this->locks->createLock($this->lockName(), 0.1, false)->acquire());

        self::assertNotNull($this->tokens->of($this->sessionId));
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
    }

    public function testWhileTheProviderDoesNotAnswerTheTokenIsUsedUntilItExpires(): void
    {
        StubOidcProvider::answerRefresh(static fn(): MockResponse => new MockResponse('', ['http_code' => 503]));
        $stored = $this->store(SessionTokens::LAST_USE + 1);
        self::assertEquals($stored, $this->tokens->of($this->sessionId));

        $expired = $this->store(SessionTokens::LAST_USE);
        try {
            $this->tokens->of($this->sessionId);
            self::fail('An expired token was used.');
        } catch (RefreshUnavailable) {
        }
        self::assertEquals($expired, $this->store->load($this->sessionId));
        self::assertSame(0, $this->redis->exists($this->lockName()), 'the lock is released');
        self::assertFalse($this->request->attributes->has(SessionTokens::REFRESHED));
    }

    public function testARequestAsksAProviderThatDoesNotAnswerOnlyOnce(): void
    {
        $asked = 0;
        StubOidcProvider::answerRefresh(static function () use (&$asked): MockResponse {
            ++$asked;

            return new MockResponse('', ['http_code' => 503]);
        });
        $this->store(0);

        for ($call = 0; $call < 3; ++$call) {
            try {
                $this->tokens->of($this->sessionId);
                self::fail('An expired token was used.');
            } catch (RefreshUnavailable) {
            }
        }

        self::assertSame(1, $asked);
    }

    public function testARefusedRefreshDeletesTheTokens(): void
    {
        $this->store(SessionTokens::LAST_USE + 1);
        StubOidcProvider::answerRefresh(static fn(): MockResponse => StubOidcProvider::refusal('invalid_grant'));

        $this->assertLoginExpired();
        self::assertSame(0, $this->redis->exists($this->lockName()), 'the lock is released');
    }

    public function testASessionThatEndsDuringTheRefreshStaysWithoutTokens(): void
    {
        $this->store(0);
        StubOidcProvider::answerRefresh(function (): null {
            $this->store->delete($this->sessionId);

            return null;
        });

        $this->assertLoginExpired();
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
        self::assertFalse($this->request->attributes->has(SessionTokens::REFRESHED));
    }

    #[TestWith([self::MAX_AGE, 'refresh'])]
    #[TestWith([600, null])]
    public function testATokenThatMayNotBeRefreshedIsUsedUntilItExpires(int $loggedInAgo, ?string $refreshToken): void
    {
        $stored = $this->store(SessionTokens::LAST_USE + 1, $loggedInAgo, $refreshToken);
        self::assertEquals($stored, $this->tokens->of($this->sessionId));

        $this->store(SessionTokens::LAST_USE, $loggedInAgo, $refreshToken);
        $this->assertLoginExpired();
        self::assertSame(0, StubOidcProvider::acceptedRefreshes());
    }

    public function testTheTokensAreRefreshedUntilTheLoginIsTooOld(): void
    {
        $this->store(0, self::MAX_AGE - 1);

        self::assertNotNull($this->tokens->of($this->sessionId));
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
    }

    private function assertLoginExpired(): void
    {
        try {
            $this->tokens->of($this->sessionId);
            self::fail('The session has an access token.');
        } catch (LoginExpired) {
        }
        self::assertSame(0, $this->redis->exists(TokenStore::PREFIX . $this->sessionId));
    }

    private function store(?int $expiresIn, int $loggedInAgo = 0, ?string $refreshToken = 'refresh'): OidcTokens
    {
        $tokens = new OidcTokens(
            'access-' . bin2hex(random_bytes(8)),
            StubOidcProvider::idToken(),
            null === $refreshToken ? null : $refreshToken . '-' . bin2hex(random_bytes(8)),
            null === $expiresIn ? null : $this->now + $expiresIn,
            $this->now - $loggedInAgo,
        );
        $this->store->save($this->sessionId, $tokens);

        return $tokens;
    }

    private function lockName(): string
    {
        return SessionTokens::LOCK_PREFIX . hash('sha256', $this->sessionId);
    }
}
