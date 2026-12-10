<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Http\LoginFailedController;
use GardenManager\Web\Authentication\Infrastructure\Security\OidcUserProvider;
use GardenManager\Web\Authentication\Infrastructure\Security\StoreTokensOnLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Home\Infrastructure\Http\LandingController;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The login of web through oidc_login against the stub provider, with the session in the mock file storage of the
 * test environment and the token store in Valkey.
 */
#[CoversClass(OidcUserProvider::class)]
#[CoversClass(StoreTokensOnLogin::class)]
#[CoversClass(WebUser::class)]
#[CoversClass(TokenStore::class)]
#[CoversClass(LandingController::class)]
#[CoversClass(LoginFailedController::class)]
final class OidcLoginTest extends WebTestCase
{
    private const string APP = 'https://app.gm.localtest.me';
    /** The mock session storage of the test environment names its cookie so; the session options name it. */
    private const string SESSION_COOKIE = 'MOCKSESSID';
    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    /** UUIDv5 of SUBJECT in the CELL_NAMESPACE of .env.test, computed with Python's uuid.uuid5(). */
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string NAME = 'Alice Example';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, self::NAME);
    }

    public function testAnUnauthenticatedRequestRedirectsToTheProviderWithPkceS256(): void
    {
        $this->browser->request('GET', self::APP . '/');

        $query = $this->authorizationRequest($this->browser->getResponse());
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertSame(StubOidcProvider::CLIENT_ID, $query['client_id'] ?? null);
        self::assertSame(self::APP . '/oidc/callback', $query['redirect_uri'] ?? null);
        self::assertSame(['email', 'offline_access', 'openid', 'profile'], self::sorted(explode(' ', $query['scope'] ?? '')));
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge'] ?? '');
        self::assertNotSame('', $query['state'] ?? '');
        self::assertNotSame('', $query['nonce'] ?? '');
    }

    public function testTheLoginEntryRouteRedirectsToTheProvider(): void
    {
        $this->browser->request('GET', self::APP . '/oidc/start');

        $query = $this->authorizationRequest($this->browser->getResponse());
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertSame(self::APP . '/oidc/callback', $query['redirect_uri'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function failedCallbacks(): iterable
    {
        yield 'an outdated state' => [['code' => 'the-code', 'state' => 'outdated'], false];
        yield 'an error of the provider for a started login' => [['error' => 'access_denied'], true];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('failedCallbacks')]
    public function testAFailedCallbackLandsOnAPageThatStartsAgain(array $query, bool $started): void
    {
        if ($started) {
            $this->browser->request('GET', self::APP . '/');
            $query['state'] = $this->authorizationRequest($this->browser->getResponse())['state'] ?? '';
        }

        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query($query));

        self::assertResponseRedirects(self::APP . '/login/failed');
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Sign-in failed');
        self::assertSelectorExists('a[data-test="retry"][href="/oidc/start"]');
        self::assertNull($this->signedInUserOrNull());
    }

    public function testAFailedCallbackOfASignedInUserLeadsBackToTheLandingPage(): void
    {
        $this->signIn();

        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query(['code' => 'the-code', 'state' => 'used']));
        self::assertResponseRedirects(self::APP . '/login/failed');
        $this->browser->followRedirect();

        self::assertResponseRedirects('/');
        $this->browser->followRedirect();
        self::assertSelectorTextSame('[data-test="signed-in-as"]', 'Signed in as ' . self::NAME);
    }

    public function testALoginWhoseTokensCannotBeStoredLeavesNoLoginAndNoToken(): void
    {
        $this->browser->disableReboot();
        $this->browser->request('GET', self::APP . '/');
        $query = $this->authorizationRequest($this->browser->getResponse());
        self::getContainer()->set(TokenStore::class, new TokenStore(new Redis(), random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), 600));

        $this->returnFromProvider($query);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        $payload = serialize($this->browser->getRequest()->getSession()->all());
        foreach (StubOidcProvider::lastIssued() as $kind => $value) {
            self::assertStringNotContainsString($value, $payload, $kind . ' in the session');
        }
        self::assertStringNotContainsString(self::PRINCIPAL_ID, $payload);
        $this->browser->request('GET', self::APP . '/');
        $this->authorizationRequest($this->browser->getResponse());
    }

    public function testTheCodeIsExchangedWithTheVerifierOfTheChallengeAndTheClientCredentials(): void
    {
        $this->browser->request('GET', self::APP . '/');
        $query = $this->authorizationRequest($this->browser->getResponse());
        $this->returnFromProvider($query);

        $form = StubOidcProvider::lastTokenRequest();
        self::assertSame('authorization_code', $form['grant_type'] ?? null);
        self::assertSame('the-code', $form['code'] ?? null);
        self::assertSame(self::APP . '/oidc/callback', $form['redirect_uri'] ?? null);
        self::assertSame($query['code_challenge'] ?? null, self::base64url(hash('sha256', $form['code_verifier'] ?? '', true)));
        self::assertSame(
            'Basic ' . base64_encode(StubOidcProvider::CLIENT_ID . ':' . StubOidcProvider::CLIENT_SECRET),
            StubOidcProvider::lastTokenAuthorization(),
        );
    }

    public function testAfterLoginTheUserLandsOnTheLandingPageWithTheirName(): void
    {
        $this->signIn();

        self::assertResponseIsSuccessful();
        self::assertSame(self::APP . '/', $this->browser->getRequest()->getUri());
        self::assertSelectorTextSame('[data-test="signed-in-as"]', 'Signed in as ' . self::NAME);
    }

    public function testTheSessionCookieIsSecureHttpOnlyAndLax(): void
    {
        $options = self::getContainer()->getParameter('session.storage.options');
        self::assertIsArray($options);
        self::assertSame('__Host-gm_session', $options['name'] ?? null);

        $this->browser->request('GET', self::APP . '/');
        $this->returnFromProvider($this->authorizationRequest($this->browser->getResponse()));

        $cookies = array_values(array_filter(
            $this->browser->getResponse()->headers->getCookies(),
            static fn(ResponseCookie $cookie): bool => self::SESSION_COOKIE === $cookie->getName(),
        ));
        self::assertCount(1, $cookies);
        $cookie = $cookies[0];
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(ResponseCookie::SAMESITE_LAX, $cookie->getSameSite());
        self::assertSame('/', $cookie->getPath());
        self::assertStringNotContainsStringIgnoringCase('domain=', (string) $cookie);
    }

    public function testNoTokenIsInACookieInTheHtmlOrInTheSessionButAllAreInTheTokenStore(): void
    {
        $this->signIn();
        $issued = StubOidcProvider::lastIssued();
        $html = (string) $this->browser->getResponse()->getContent();
        $cookies = $this->browser->getCookieJar()->all();
        $sessionId = ($cookies[0] ?? self::fail('No session cookie.'))->getValue();
        $session = $this->browser->getRequest()->getSession();
        $payload = serialize($session->all());

        self::assertSame([self::SESSION_COOKIE], array_map(static fn(Cookie $cookie): string => $cookie->getName(), $cookies));
        foreach ($issued as $kind => $value) {
            self::assertStringNotContainsString($value, $sessionId, $kind . ' in the cookie');
            self::assertStringNotContainsString($value, $html, $kind . ' in the HTML');
            self::assertStringNotContainsString($value, $payload, $kind . ' in the session');
        }
        foreach (['oauth2_access_token', 'oidc_id_token', 'oauth2_refresh_token', 'oauth2_access_token_expires_at'] as $attribute) {
            self::assertStringNotContainsString($attribute, $payload);
        }
        self::assertStringContainsString(self::PRINCIPAL_ID, $payload);

        $tokens = $this->tokenStore()->load($sessionId);
        self::assertInstanceOf(OidcTokens::class, $tokens);
        self::assertSame($issued['access_token'], $tokens->accessToken);
        self::assertSame($issued['id_token'], $tokens->idToken);
        self::assertSame($issued['refresh_token'], $tokens->refreshToken);
        self::assertEqualsWithDelta(time() + 300, $tokens->accessTokenExpiresAt, 10);
    }

    public function testWithoutItsSessionTheNextRequestStartsANewLogin(): void
    {
        $this->signIn();
        $sessionId = $this->sessionCookie()->getValue();
        $file = sprintf('%s/sessions/%s.mocksess', $this->browser->getKernel()->getCacheDir(), $sessionId);
        self::assertFileExists($file);
        unlink($file);

        $this->browser->request('GET', self::APP . '/');

        $this->authorizationRequest($this->browser->getResponse());
    }

    public function testThePrincipalIdIsTheSameAcrossTwoLogins(): void
    {
        $this->signIn();
        $first = $this->signedInUser();
        $firstSession = $this->sessionCookie()->getValue();

        $this->browser->restart();
        $this->signIn();
        $second = $this->signedInUser();

        self::assertNotSame($firstSession, $this->sessionCookie()->getValue());
        self::assertSame(self::PRINCIPAL_ID, $first->principalId);
        self::assertSame(self::PRINCIPAL_ID, $second->principalId);
    }

    /**
     * Requests the landing page, completes the login at the stub and follows the redirect back.
     */
    private function signIn(): void
    {
        $this->browser->request('GET', self::APP . '/');
        $this->returnFromProvider($this->authorizationRequest($this->browser->getResponse()));
        self::assertResponseRedirects(self::APP . '/');
        $this->browser->followRedirect();
    }

    /**
     * Answers an authorization request as the provider does after the user signed in.
     *
     * @param array<string, string> $query
     */
    private function returnFromProvider(array $query): void
    {
        StubOidcProvider::expectNonce($query['nonce'] ?? '');
        $this->browser->request('GET', self::APP . '/oidc/callback?' . http_build_query(['code' => 'the-code', 'state' => $query['state'] ?? '']));
    }

    /**
     * Asserts a redirect to the authorization endpoint of the stub and returns its query.
     *
     * @return array<string, string>
     */
    private function authorizationRequest(Response $response): array
    {
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith(StubOidcProvider::AUTHORIZE . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $fields = [];
        foreach ($query as $name => $value) {
            if (is_string($value)) {
                $fields[(string) $name] = $value;
            }
        }

        return $fields;
    }

    private function sessionCookie(): Cookie
    {
        return $this->browser->getCookieJar()->get(self::SESSION_COOKIE, '/', 'app.gm.localtest.me')
            ?? throw new LogicException('The browser holds no session cookie.');
    }

    private function signedInUser(): WebUser
    {
        $user = $this->signedInUserOrNull();
        self::assertInstanceOf(WebUser::class, $user);

        return $user;
    }

    private function signedInUserOrNull(): ?WebUser
    {
        $tokenStorage = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $user = $tokenStorage->getToken()?->getUser();

        return $user instanceof WebUser ? $user : null;
    }

    private function tokenStore(): TokenStore
    {
        $store = self::getContainer()->get(TokenStore::class);
        self::assertInstanceOf(TokenStore::class, $store);

        return $store;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
