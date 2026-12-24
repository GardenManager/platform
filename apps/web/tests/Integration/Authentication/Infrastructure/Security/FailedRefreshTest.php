<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\Authentication\Infrastructure\Security\RestartLoginOnRefusedToken;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\LoginExpired;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshUnavailable;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the user sees when the access token of the session expired and the refresh fails.
 */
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

    private KernelBrowser $browser;
    private string $sessionId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        self::signIn($this->browser);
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
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testARefusedRefreshOfAPartOfThePageAsksForALoginOfThePage(): void
    {
        $this->refuse();

        $this->browser->request('GET', self::SETTINGS, server: ['HTTP_TURBO_FRAME' => 'tenancy-settings']);
        self::assertResponseRedirects(self::SETTINGS);
        $this->browser->request('GET', self::SETTINGS, server: ['HTTP_TURBO_FRAME' => 'tenancy-settings']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHeaderSame(LoginEntryPoint::MARKER, '1');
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

    private function refuse(): void
    {
        StubOidcProvider::answerRefresh(static fn(): MockResponse => StubOidcProvider::refusal('invalid_grant'));
    }
}
