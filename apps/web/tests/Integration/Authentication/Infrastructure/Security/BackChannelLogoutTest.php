<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Web\Authentication\Infrastructure\Security\EndedSessionPool;
use GardenManager\Web\Authentication\Infrastructure\Security\EndSessionEndedAtProvider;
use GardenManager\Web\Authentication\Infrastructure\Security\ForgetEndedSessionOnLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The provider ends one of its sessions and posts a logout token, and the browser of that session comes back.
 */
#[CoversClass(EndedSessionPool::class)]
#[CoversClass(EndSessionEndedAtProvider::class)]
#[CoversClass(ForgetEndedSessionOnLogin::class)]
final class BackChannelLogoutTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string ENDPOINT = self::APP . '/oidc/backchannel-logout';
    /** A visit of Turbo Drive. */
    private const array FETCHED = ['HTTP_X_TURBO_REQUEST_ID' => '3f1c'];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        CapturedLog::clear();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
    }

    public function testTheNextPageStartsALoginAndTheSessionIsGoneWithItsTokens(): void
    {
        self::signIn($this->browser);
        $sessionId = $this->sessionId();

        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/?page=2');

        $login = self::authorizationRequest($this->browser->getResponse());
        self::assertFalse(self::hasTokens($sessionId));
        self::assertNotSame($sessionId, $this->sessionId());

        self::returnFromProvider($this->browser, $login);
        self::assertResponseRedirects(self::APP . '/?page=2');
        self::assertSame([['info', 'Your session expired, so you were signed in again.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertResponseIsSuccessful();
    }

    public function testAFetchedRequestGetsTheMarkerOfAnExpiredLogin(): void
    {
        self::signIn($this->browser);
        $sessionId = $this->sessionId();

        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/', server: self::FETCHED);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame(LoginEntryPoint::MARKER, '1');
        self::assertFalse(self::hasTokens($sessionId));
    }

    public function testTheSameLogoutMayArriveTwice(): void
    {
        self::signIn($this->browser);

        $this->endSessionAtProvider();
        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/');

        self::authorizationRequest($this->browser->getResponse());
        self::assertCount(1, self::reportedLogouts());
    }

    public function testIdentityHearsOfTheLogoutAndTheRefreshTokenIsRevoked(): void
    {
        self::signIn($this->browser);
        $issued = StubOidcProvider::lastIssued();

        $this->endSessionAtProvider();
        self::assertSame([], self::reportedLogouts(), 'the provider posts without the browser');
        $this->browser->request('GET', self::APP . '/');

        self::assertSame(['Bearer ' . $issued['access_token']], self::reportedLogouts());
        self::assertSame([$issued['refresh_token']], array_column(StubOidcProvider::revocations(), 'token'));
        $this->browser->request('GET', self::APP . '/');
        self::assertCount(1, self::reportedLogouts());
        self::assertCount(1, StubOidcProvider::revocations());
    }

    public function testAnExpiredAccessTokenIsNeitherRefreshedNorReported(): void
    {
        self::signIn($this->browser);
        $issued = StubOidcProvider::lastIssued();
        self::expireAccessToken($this->sessionId());

        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/');

        self::authorizationRequest($this->browser->getResponse());
        self::assertSame([], self::reportedLogouts());
        self::assertSame($issued, StubOidcProvider::lastIssued());
        self::assertSame([$issued['refresh_token']], array_column(StubOidcProvider::revocations(), 'token'));
        self::assertContains(sprintf('The provider ended the session of %s; the access token expired, so the audit log does not hold the logout.', self::PRINCIPAL_ID), CapturedLog::messages('notice'));
    }

    public function testFailuresOfIdentityAndTheProviderKeepNoSession(): void
    {
        self::signIn($this->browser);
        $sessionId = $this->sessionId();
        StubIdentityApi::answer('DELETE', StubIdentityApi::SESSION, new MockResponse('', ['http_code' => 500]));
        StubOidcProvider::answer(StubOidcProvider::REVOCATION, new MockResponse('', ['error' => 'Connection refused']));

        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/');

        self::authorizationRequest($this->browser->getResponse());
        self::assertFalse(self::hasTokens($sessionId));
        $warnings = CapturedLog::messages('warning');
        self::assertNotSame([], array_filter($warnings, static fn(string $message): bool => str_starts_with($message, 'identity did not record the logout')));
        self::assertContains('The provider did not revoke the refresh token of a logout: it did not answer.', $warnings);
    }

    /**
     * The provider announces the end of its session at a logout of web, but the browser never ran the flow that ends it.
     */
    public function testALoginAtTheSameSessionOfTheProviderStands(): void
    {
        self::signIn($this->browser);
        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/');

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/');
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/');
        self::authorizationRequest($this->browser->getResponse());
    }

    public function testALoginStartedInTheEndedSessionSucceeds(): void
    {
        self::signIn($this->browser);
        $issued = StubOidcProvider::lastIssued();
        $this->endSessionAtProvider();
        $this->browser->request('GET', self::APP . '/oidc/start');

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseStatusCodeSame(302);
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseIsSuccessful();
        self::assertSame(['Bearer ' . $issued['access_token']], self::reportedLogouts());
        $session = array_filter(StubIdentityApi::requests(), static fn(array $request): bool => StubIdentityApi::SESSION === $request['url']);
        self::assertSame(['POST', 'DELETE', 'POST'], array_column($session, 'method'), 'identity hears of the logout before the new login');
    }

    /**
     * The page asks for no user, but any log line does, such as that of a failed discovery of the provider.
     */
    public function testTheSessionNeverHoldsTheTokenOfAnInvitation(): void
    {
        self::signIn($this->browser);
        $sessionId = $this->sessionId();
        $this->endSessionAtProvider();
        StubOidcProvider::answer(StubOidcProvider::DISCOVERY, new MockResponse('', ['error' => 'Connection refused']));

        $this->browser->request('GET', self::APP . '/invitation?token=the-invitation-token');

        self::assertFalse(self::hasTokens($sessionId), 'the request did not notice the end of the session');
        self::assertStringNotContainsString('the-invitation-token', serialize($this->browser->getRequest()->getSession()->all()));
    }

    public function testTheUserMenuOfAnEndedSessionLeadsToTheSignedOutPage(): void
    {
        self::signIn($this->browser);
        $form = $this->browser->getCrawler()->filter('form#shell-sign-out')->form();
        $this->endSessionAtProvider();

        $this->browser->submit($form, serverParameters: ['HTTP_ORIGIN' => self::APP]);

        self::assertStringStartsWith('/signed-out?state=', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertCount(1, self::reportedLogouts());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedClaims(): iterable
    {
        yield 'another issuer' => [['iss' => 'https://other.test/']];
        yield 'another audience' => [['aud' => 'other']];
        yield 'expired' => [['iat' => time() - 600, 'exp' => time() - 300]];
        yield 'no exp' => [['exp' => null]];
        yield 'no sid' => [['sid' => null]];
        yield 'no logout event' => [['events' => null]];
        yield 'a nonce' => [['nonce' => 'the-nonce']];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('refusedClaims')]
    public function testARefusedTokenEndsNoSession(array $claims): void
    {
        self::signIn($this->browser);

        $this->assertRefused(['logout_token' => StubOidcProvider::logoutToken($claims)]);
    }

    public function testATokenWithAnotherSignatureEndsNoSession(): void
    {
        self::signIn($this->browser);
        $signature = strrchr(StubOidcProvider::logoutToken(['sid' => 'another-session']), '.');

        $this->assertRefused(['logout_token' => preg_replace('/\.[^.]+$/', (string) $signature, StubOidcProvider::logoutToken()) ?? '']);
    }

    public function testAnIdTokenEndsNoSession(): void
    {
        self::signIn($this->browser);

        $this->assertRefused(['logout_token' => StubOidcProvider::lastIssued()['id_token']]);
    }

    public function testARequestWithoutATokenEndsNoSession(): void
    {
        self::signIn($this->browser);

        $this->assertRefused([]);
    }

    public function testNoLogLineAndNoSpanHoldsALogoutToken(): void
    {
        self::signIn($this->browser);
        $token = StubOidcProvider::logoutToken();
        $tokens = [$token, StubOidcProvider::logoutToken(['exp' => null]), substr($token, 0, -8) . 'AAAAAAAA'];
        $spans = RecordedSpans::start();
        try {
            foreach ($tokens as $posted) {
                $this->browser->request('POST', self::ENDPOINT, ['logout_token' => $posted]);
            }
            $this->browser->request('GET', self::APP . '/');
            $recorded = $spans->dump();
        } finally {
            $spans->stop();
        }

        self::assertStringContainsString('backchannel', $recorded);
        self::assertNotSame([], CapturedLog::messages('warning'));
        foreach ($tokens as $posted) {
            foreach (array_slice(explode('.', $posted), 1) as $part) {
                self::assertStringNotContainsString($part, CapturedLog::output());
                self::assertStringNotContainsString($part, $recorded);
            }
        }
    }

    /**
     * Hands the logout token of the session of the user to web, as the provider does: without a cookie.
     */
    private function endSessionAtProvider(): void
    {
        $this->post(['logout_token' => StubOidcProvider::logoutToken()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->browser->getResponse()->headers->getCookies());
    }

    /**
     * @param array<string, string> $form
     */
    private function assertRefused(array $form): void
    {
        $this->post($form);

        self::assertResponseStatusCodeSame(400);
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseIsSuccessful();
        self::assertSame([], self::reportedLogouts());
    }

    /**
     * @param array<string, string> $form
     */
    private function post(array $form): void
    {
        $cookies = $this->browser->getCookieJar()->all();
        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', self::ENDPOINT, $form);
        foreach ($cookies as $cookie) {
            $this->browser->getCookieJar()->set($cookie);
        }
    }

    private function sessionId(): string
    {
        $cookie = $this->browser->getCookieJar()->get('MOCKSESSID', '/', 'app.gm.localtest.me');
        self::assertNotNull($cookie);

        return $cookie->getValue();
    }

    private static function hasTokens(string $sessionId): bool
    {
        return 1 === Valkey::connect()->exists(TokenStore::PREFIX . $sessionId);
    }

    /**
     * @return list<string> the authorization headers of the logouts that identity was told
     */
    private static function reportedLogouts(): array
    {
        $logouts = array_filter(StubIdentityApi::requests(), static fn(array $request): bool => 'DELETE' === $request['method'] && StubIdentityApi::SESSION === $request['url']);

        return array_map(static fn(array $request): string => $request['headers']['authorization'][0] ?? '', array_values($logouts));
    }
}
