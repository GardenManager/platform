<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Http\SignedOutController;
use GardenManager\Web\Authentication\Infrastructure\Security\EndSessionOnLogout;
use GardenManager\Web\Authentication\Infrastructure\Security\ForgetLogoutOnLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\RevokeTokensAfterLogout;
use GardenManager\Web\Authentication\Infrastructure\Security\SignedOut;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The logout of the user menu, by way of the provider and without it, and the signed-out page it ends on.
 */
#[CoversClass(EndSessionOnLogout::class)]
#[CoversClass(ForgetLogoutOnLogin::class)]
#[CoversClass(RevokeTokensAfterLogout::class)]
#[CoversClass(SignedOut::class)]
#[CoversClass(SignedOutController::class)]
final class LogoutTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string HOST = 'app.gm.localtest.me';
    /** The mock session storage of the test environment names its cookie so. */
    private const string SESSION_COOKIE = 'MOCKSESSID';
    private const string LOCAL_ONLY = 'You are signed out of Garden Manager only.';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        CapturedLog::clear();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
    }

    public function testTheUserMenuLogsOutThroughTheEndSessionEndpointAndBackToTheSignedOutPage(): void
    {
        self::signIn($this->browser);
        $issued = StubOidcProvider::lastIssued();

        $query = $this->logOut();

        self::assertSame(['id_token_hint', 'post_logout_redirect_uri', 'state'], $query['parameters']);
        self::assertSame($issued['id_token'], $query['id_token_hint']);
        self::assertSame(self::APP . '/signed-out', $query['post_logout_redirect_uri']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $query['state']);

        $page = $this->browser->request('GET', $query['post_logout_redirect_uri'] . '?state=' . $query['state']);
        self::assertResponseIsSuccessful();
        self::assertSame('You are signed out', $page->filter('h1')->text());
        self::assertSame('You are signed out of Garden Manager.', $page->filter('[data-test=signed-out-message]')->text());
        self::assertSame('/login', $page->filter('[data-test=sign-in-again]')->attr('href'));
        self::assertNotContains('Translation not found.', CapturedLog::messages());
    }

    public function testTheLogoutEndsTheSessionWithItsTokensAndExpiresItsCookie(): void
    {
        self::signIn($this->browser);
        $sessionId = $this->sessionId();
        self::assertTrue(self::hasTokens($sessionId));

        $this->logOut();

        self::assertFalse(self::hasTokens($sessionId));
        self::assertResponseHeaderSame('Clear-Site-Data', '"cache"');
        $cookies = array_filter($this->browser->getResponse()->headers->getCookies(), static fn(Cookie $cookie): bool => self::SESSION_COOKIE === $cookie->getName());
        self::assertCount(1, $cookies);
        self::assertTrue(current($cookies)->isCleared());
        self::assertNull($this->browser->getCookieJar()->get(self::SESSION_COOKIE, '/', self::HOST));
        $this->browser->request('GET', self::APP . '/');
        self::authorizationRequest($this->browser->getResponse());
    }

    public function testTheLogoutKeepsTheLastUsedTenant(): void
    {
        self::signIn($this->browser);
        $key = LastUsedTenant::PREFIX . self::PRINCIPAL_ID;
        Valkey::connect()->set($key, StubIdentityApi::TENANT_ID);

        $this->logOut();

        self::assertSame(StubIdentityApi::TENANT_ID, Valkey::connect()->get($key));
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function forgeries(): iterable
    {
        yield 'no token' => [[], ['HTTP_ORIGIN' => self::APP]];
        yield 'a made-up token' => [['_csrf_token' => 'made-up'], ['HTTP_ORIGIN' => self::APP]];
        yield 'another origin' => [['_csrf_token' => 'csrf-token'], ['HTTP_ORIGIN' => 'https://evil.example']];
        yield 'another site by its fetch metadata' => [['_csrf_token' => 'csrf-token'], ['HTTP_SEC_FETCH_SITE' => 'cross-site']];
        yield 'no origin' => [['_csrf_token' => 'csrf-token'], []];
    }

    /**
     * @param array<string, string> $form
     * @param array<string, string> $server
     */
    #[DataProvider('forgeries')]
    public function testALogoutWithoutAValidCsrfTokenIsRefusedAndTheSessionStays(array $form, array $server): void
    {
        self::signIn($this->browser);
        // The browser of the test sends the page it was on.
        $this->browser->getHistory()->clear();

        $this->browser->request('POST', self::APP . '/logout', $form, server: $server);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::reportedLogouts());
        self::assertSame([], StubOidcProvider::revocations());
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseIsSuccessful();
    }

    public function testALinkDoesNotLogOut(): void
    {
        self::signIn($this->browser);

        $this->browser->request('GET', self::APP . '/logout?_csrf_token=csrf-token');

        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusableEndpoints(): iterable
    {
        yield 'none' => [null];
        yield 'one without TLS' => ['http://oidc.test/end-session'];
    }

    #[DataProvider('unusableEndpoints')]
    public function testWithoutAnEndSessionEndpointTheLogoutIsALocalOneAndSaysSo(?string $endpoint): void
    {
        StubOidcProvider::announce('end_session_endpoint', $endpoint);
        self::signIn($this->browser);

        $this->assertLocalLogout();
    }

    public function testWithoutADiscoveryDocumentTheLogoutIsALocalOne(): void
    {
        self::signIn($this->browser);
        $discovery = self::getContainer()->get('cache.security.discovery');
        self::assertInstanceOf(CacheItemPoolInterface::class, $discovery);
        $discovery->clear();
        StubOidcProvider::answer(StubOidcProvider::DISCOVERY, new MockResponse('', ['error' => 'Connection refused']));

        $this->assertLocalLogout();
    }

    public function testAnEndSessionEndpointWithAQueryKeepsIt(): void
    {
        StubOidcProvider::announce('end_session_endpoint', StubOidcProvider::END_SESSION . '?realm=garden');
        self::signIn($this->browser);

        self::assertSame(['realm', 'id_token_hint', 'post_logout_redirect_uri', 'state'], $this->logOut()['parameters']);
    }

    public function testIdentityHearsOfTheLogoutWithTheAccessTokenOfTheSession(): void
    {
        self::signIn($this->browser);

        $this->logOut();

        self::assertSame(['Bearer ' . StubOidcProvider::lastIssued()['access_token']], self::reportedLogouts());
    }

    public function testAnExpiredAccessTokenIsRefreshedForIdentityAndTheNewTokensEndTheSession(): void
    {
        self::signIn($this->browser);
        $first = StubOidcProvider::lastIssued();
        self::expireAccessToken($this->sessionId());

        $query = $this->logOut();

        $refreshed = StubOidcProvider::lastIssued();
        self::assertNotSame($first, $refreshed);
        self::assertSame(['Bearer ' . $refreshed['access_token']], self::reportedLogouts());
        self::assertSame($refreshed['id_token'], $query['id_token_hint']);
        self::assertSame([$refreshed['refresh_token']], array_column(StubOidcProvider::revocations(), 'token'));
        self::assertNotContains('The login hook of identity failed after the tokens were refreshed: {message}', CapturedLog::messages(), 'the login hook is for a session that goes on');
        self::assertSame('DELETE', StubIdentityApi::lastRequest()['method']);
    }

    public function testARefusedRefreshStillEndsTheSessionAtTheProvider(): void
    {
        self::signIn($this->browser);
        $issued = StubOidcProvider::lastIssued();
        self::expireAccessToken($this->sessionId());
        StubOidcProvider::answerRefresh(static fn(): MockResponse => StubOidcProvider::refusal('invalid_grant'));

        self::assertSame($issued['id_token'], $this->logOut()['id_token_hint']);
        self::assertSame([], self::reportedLogouts());
    }

    public function testTheLogoutStandsWhenIdentityFails(): void
    {
        self::signIn($this->browser);
        $sessionId = $this->sessionId();
        StubIdentityApi::answer('DELETE', StubIdentityApi::SESSION, new MockResponse('', ['http_code' => 500]));

        $this->logOut();

        self::assertFalse(self::hasTokens($sessionId));
        self::assertNotSame([], array_filter(CapturedLog::messages(), static fn(string $message): bool => str_starts_with($message, 'identity did not record the logout')));
    }

    public function testTheRefreshTokenIsRevokedAtTheProvider(): void
    {
        self::signIn($this->browser);

        $this->logOut();

        self::assertSame([[
            'client_id' => StubOidcProvider::CLIENT_ID,
            'token' => StubOidcProvider::lastIssued()['refresh_token'],
            'token_type_hint' => 'refresh_token',
            'authorization' => 'Basic ' . base64_encode(StubOidcProvider::CLIENT_ID . ':' . StubOidcProvider::CLIENT_SECRET),
        ]], StubOidcProvider::revocations());
    }

    /**
     * @return iterable<string, array{string|null, MockResponse|null, string}>
     */
    public static function failedRevocations(): iterable
    {
        yield 'no endpoint' => [null, null, 'Discovery gives no revocation endpoint'];
        yield 'a refusal' => [StubOidcProvider::REVOCATION, new MockResponse('{"error":"invalid_client"}', ['http_code' => 401]), 'it answered with status'];
        yield 'no answer' => [StubOidcProvider::REVOCATION, new MockResponse('', ['error' => 'Connection refused']), 'it did not answer'];
    }

    #[DataProvider('failedRevocations')]
    public function testTheLogoutStandsWhenTheProviderDoesNotRevoke(?string $endpoint, ?MockResponse $answer, string $message): void
    {
        StubOidcProvider::announce('revocation_endpoint', $endpoint);
        if (null !== $answer) {
            StubOidcProvider::answer(StubOidcProvider::REVOCATION, $answer);
        }
        self::signIn($this->browser);

        $this->logOut();

        self::assertNotSame([], array_filter(CapturedLog::messages(), static fn(string $line): bool => str_contains($line, $message)));
        self::assertStringNotContainsString(StubOidcProvider::lastIssued()['refresh_token'], CapturedLog::output());
    }

    public function testALogoutWithoutALoginShowsTheSignedOutPage(): void
    {
        $this->browser->request('POST', self::APP . '/logout', ['_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => self::APP]);

        self::assertResponseStatusCodeSame(303);
        $page = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::LOCAL_ONLY, $page->filter('[data-test=signed-out-message]')->text());
        self::assertSame([], StubIdentityApi::requests());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherStates(): iterable
    {
        yield 'none' => [''];
        yield 'another' => ['?state=' . str_repeat('0', 32)];
    }

    #[DataProvider('otherStates')]
    public function testTheSignedOutPageNeedsTheStateOfTheLogout(string $query): void
    {
        self::signIn($this->browser);
        $this->logOut();

        $this->browser->request('GET', self::APP . '/signed-out' . $query);

        self::assertResponseRedirects('/');
    }

    public function testTheSignedOutPageNeedsALogoutOfThisBrowser(): void
    {
        self::signIn($this->browser);
        $state = $this->logOut()['state'];
        $this->browser->getCookieJar()->clear();

        $this->browser->request('GET', self::APP . '/signed-out?state=' . $state);

        self::assertResponseRedirects('/');
    }

    public function testATabThatFindsTheLoginExpiredAfterALogoutGoesToTheSignedOutPage(): void
    {
        self::signIn($this->browser);
        $state = $this->logOut()['state'];

        $this->browser->request('GET', self::APP . '/login?target=/&expired=1');

        self::assertResponseRedirects('/signed-out?state=' . $state);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testASecondLogoutWithoutALoginKeepsTheStateOfTheFirst(): void
    {
        self::signIn($this->browser);
        $state = $this->logOut()['state'];

        $this->browser->request('POST', self::APP . '/logout', ['_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => self::APP]);

        self::assertResponseRedirects('/signed-out?state=' . $state, 303);
        self::assertSame('You are signed out of Garden Manager.', $this->browser->followRedirect()->filter('[data-test=signed-out-message]')->text());
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function landings(): iterable
    {
        yield 'the landing page' => [null, self::APP . '/'];
        yield 'the last-used tenant' => [StubIdentityApi::TENANT_ID, '/t/' . StubIdentityApi::TENANT_ID];
    }

    #[DataProvider('landings')]
    public function testSigningInAgainForgetsTheLogout(?string $lastUsedTenant, string $landing): void
    {
        self::signIn($this->browser);
        $state = $this->logOut()['state'];
        if (null !== $lastUsedTenant) {
            StubIdentityApi::tenants([['id' => $lastUsedTenant, 'name' => 'Allotment East', 'status' => 'active']]);
            Valkey::connect()->set(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, $lastUsedTenant);
        }

        $this->browser->request('GET', self::APP . '/login');
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects($landing);
        self::assertNull($this->browser->getCookieJar()->get(SignedOut::COOKIE, '/', self::HOST));
        $this->browser->request('GET', self::APP . '/signed-out?state=' . $state);
        self::assertResponseRedirects('/');
    }

    public function testASignedInUserDoesNotSeeTheSignedOutPage(): void
    {
        self::signIn($this->browser);
        $this->browser->getCookieJar()->set(new BrowserCookie(SignedOut::COOKIE, str_repeat('a', 32) . '.local', domain: self::HOST, secure: true));

        $this->browser->request('GET', self::APP . '/signed-out?state=' . str_repeat('a', 32));

        self::assertResponseRedirects('/');
    }

    /**
     * Submits the form of the user menu on the page of the browser and returns the query of the end-session request, with the
     * names of its parameters.
     *
     * @return array{parameters: list<int|string>, id_token_hint: string, post_logout_redirect_uri: string, state: string}
     */
    private function logOut(): array
    {
        $location = $this->submitLogout();
        self::assertStringStartsWith(StubOidcProvider::END_SESSION . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        [$hint, $uri, $state] = [$query['id_token_hint'] ?? null, $query['post_logout_redirect_uri'] ?? null, $query['state'] ?? null];
        self::assertIsString($hint);
        self::assertIsString($uri);
        self::assertIsString($state);

        return ['parameters' => array_keys($query), 'id_token_hint' => $hint, 'post_logout_redirect_uri' => $uri, 'state' => $state];
    }

    private function assertLocalLogout(): void
    {
        $sessionId = $this->sessionId();

        self::assertStringStartsWith('/signed-out?state=', $this->submitLogout());

        self::assertFalse(self::hasTokens($sessionId));
        self::assertStringContainsString(self::LOCAL_ONLY, $this->browser->followRedirect()->filter('[data-test=signed-out-message]')->text());
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::reportedLogouts());
    }

    private function submitLogout(): string
    {
        $page = $this->browser->getCrawler();
        $button = $page->filter('[data-test=sign-out]');
        self::assertSame(['submit', 'shell-sign-out', 'false'], [$button->attr('type'), $button->attr('form'), $button->attr('data-disabled')]);
        $form = $page->filter('form#shell-sign-out');
        self::assertSame('false', $form->attr('data-turbo'), 'fetch() cannot follow the redirect to the provider');

        $this->browser->submit($form->form(), serverParameters: ['HTTP_ORIGIN' => self::APP]);

        self::assertResponseStatusCodeSame(303);

        return (string) $this->browser->getResponse()->headers->get('Location');
    }

    private function sessionId(): string
    {
        $cookie = $this->browser->getCookieJar()->get(self::SESSION_COOKIE, '/', self::HOST);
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
