<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\ExpiredLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\KeepSessionCookie;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\Authentication\Infrastructure\Security\RestartLoginOnRefusedToken;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\LoginExpired;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshUnavailable;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the user sees when the access token of the session expired and the refresh fails.
 */
#[CoversClass(ExpiredLogin::class)]
#[CoversClass(KeepSessionCookie::class)]
#[CoversClass(LoginExpired::class)]
#[CoversClass(RefreshUnavailable::class)]
#[CoversClass(RestartLoginOnRefusedToken::class)]
final class FailedRefreshTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string SETTINGS = self::APP . '/t/' . StubIdentityApi::TENANT_ID . '/settings';

    private const string EXPIRED = 'Your session expired, so you were signed in again. Changes you had not saved are lost.';

    private KernelBrowser $browser;
    private string $sessionId;
    /** The props of the Live table of the tenants on the landing page. */
    private mixed $props;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        self::signIn($this->browser);
        $this->props = json_decode((string) $this->browser->getCrawler()->filter('[data-live-props-value]')->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        $this->sessionId = $this->browser->getRequest()->getSession()->getId();
        self::expireAccessToken($this->sessionId);
        CapturedLog::clear();
    }

    public function testARefusedRefreshStartsANewLoginAtTheSamePage(): void
    {
        $this->refuse();
        $calls = count(StubIdentityApi::requests());

        $this->browser->request('GET', self::SETTINGS);

        self::assertResponseRedirects(self::SETTINGS);
        self::assertCount($calls, StubIdentityApi::requests(), 'no API was called with an expired token');
        self::assertNull(self::service(TokenStore::class)->load($this->sessionId));
        self::assertNotSame($this->sessionId, $this->browser->getRequest()->getSession()->getId());
        self::assertCount(1, array_filter(CapturedLog::messages('notice'), static fn(string $message): bool => str_starts_with($message, 'The tokens of the session cannot be refreshed')));

        $this->browser->followRedirect();
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));
        self::assertResponseRedirects(self::SETTINGS);
        $page = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame([['info', self::EXPIRED]], FlashToasts::typesAndTitles($page));
        self::assertSame([], FlashToasts::typesAndTitles($this->browser->request('GET', self::SETTINGS)), 'the message shows once');
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function fetchedRequests(): iterable
    {
        yield 'a Turbo Frame' => ['GET', self::SETTINGS, ['HTTP_TURBO_FRAME' => 'tenancy-settings', 'HTTP_X_TURBO_REQUEST_ID' => 'a1']];
        yield 'a visit of Turbo Drive' => ['GET', self::SETTINGS, ['HTTP_X_TURBO_REQUEST_ID' => 'a1']];
        yield 'the prefetch of a link' => ['GET', self::SETTINGS, ['HTTP_X_TURBO_REQUEST_ID' => 'a1', 'HTTP_X_SEC_PURPOSE' => 'prefetch']];
        yield 'a form that Turbo submits' => ['POST', self::SETTINGS, ['HTTP_X_TURBO_REQUEST_ID' => 'a1', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('fetchedRequests')]
    public function testARefusedRefreshOfAFetchedRequestAsksForALoginOfThePage(string $method, string $url, array $headers): void
    {
        $this->refuse();

        $this->browser->request($method, $url, server: $headers);

        $this->assertLoginRequired();
    }

    public function testARefusedRefreshInALiveComponentAsksForALoginOfThePage(): void
    {
        $this->refuse();

        $this->renderTenants();

        $this->assertLoginRequired();
        self::assertResponseNotHasHeader('X-Live-Redirect');
    }

    public function testASecondFetchedRequestOfTheEndedSessionLeavesTheCookieOfTheNewLogin(): void
    {
        $this->refuse();
        $this->browser->request('GET', self::SETTINGS, server: ['HTTP_TURBO_FRAME' => 'tenancy-settings']);
        $this->assertLoginRequired();

        $this->browser->request('GET', self::SETTINGS, server: ['HTTP_TURBO_FRAME' => 'tenancy-settings']);

        $this->assertLoginRequired();
    }

    public function testARefusalRightAfterTheNewLoginStartsNoFurtherLoginInALiveComponentOrAFrame(): void
    {
        $this->refuse();
        $this->renderTenants();
        $this->assertLoginRequired();
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '/', 'expired' => '1']));
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));
        self::expireAccessToken($this->browser->getRequest()->getSession()->getId());

        $this->renderTenants();

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertResponseNotHasHeader(LoginEntryPoint::MARKER);
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertStringContainsString('data-type="error"', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', self::SETTINGS, server: ['HTTP_TURBO_FRAME' => 'tenancy-settings']);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertResponseNotHasHeader(LoginEntryPoint::MARKER);
        self::assertSelectorExists('turbo-frame#tenancy-settings');
    }

    public function testWithoutTheProviderThePageFailsAndTheSessionGoesOnOnceItIsBack(): void
    {
        StubOidcProvider::answerRefresh(static fn(): MockResponse => new MockResponse('', ['http_code' => 502]));

        $this->browser->request('GET', self::SETTINGS);

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        self::assertSelectorExists('[data-test="shell-header"]');
        self::assertNotNull(self::service(TokenStore::class)->load($this->sessionId));

        StubOidcProvider::answerRefresh(static fn(): null => null);
        $this->browser->request('GET', self::SETTINGS);

        self::assertResponseIsSuccessful();
        self::assertSame($this->sessionId, $this->browser->getRequest()->getSession()->getId());
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
    }

    /**
     * The 401 with the marker; the session and its tokens are gone, and the cookie of the browser is left alone.
     */
    private function assertLoginRequired(): void
    {
        $response = $this->browser->getResponse();
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('1', $response->headers->get(LoginEntryPoint::MARKER));
        self::assertFalse($response->headers->has('Location'));
        self::assertSame('', (string) $response->getContent());
        self::assertSame([], $response->headers->getCookies());
        self::assertNull(self::service(TokenStore::class)->load($this->sessionId));
        self::assertSame($this->sessionId, $this->browser->getCookieJar()->get('MOCKSESSID', '/', 'app.gm.localtest.me')?->getValue());
    }

    /**
     * Renders the Live table of the tenants, which calls identity, as the browser of Live Components does.
     */
    private function renderTenants(): void
    {
        $this->browser->request(
            'POST',
            self::APP . '/_live/DesignSystem:DataTable',
            ['data' => json_encode(['props' => $this->props], JSON_THROW_ON_ERROR)],
            server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_LIVE_URL' => '/'],
        );
    }

    private function refuse(): void
    {
        StubOidcProvider::answerRefresh(static fn(): MockResponse => StubOidcProvider::refusal('invalid_grant'));
    }
}
