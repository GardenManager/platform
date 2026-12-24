<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\RenewUserAfterRefresh;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The renewal of the session at identity after a request whose access token expired.
 */
#[CoversClass(RenewUserAfterRefresh::class)]
final class RenewUserAfterRefreshTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private KernelBrowser $browser;
    private string $sessionId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        self::signIn($this->browser);
        $this->sessionId = $this->browser->getRequest()->getSession()->getId();
        CapturedLog::clear();
    }

    public function testARequestThatRefreshedTheTokensRenewsTheSessionLastWithTheNewTokenAndReportsNoLogin(): void
    {
        $before = count(StubIdentityApi::requests());
        self::expireAccessToken($this->sessionId);

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseIsSuccessful();
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
        $requests = array_slice(StubIdentityApi::requests(), $before);
        self::assertGreaterThan(1, count($requests));
        self::assertSame(['PUT'], array_column(array_filter($requests, static fn(array $request): bool => StubIdentityApi::SESSION === $request['url']), 'method'));
        self::assertSame(StubIdentityApi::SESSION, StubIdentityApi::lastRequest()['url']);
        foreach ($requests as $request) {
            self::assertSame(['Bearer ' . StubOidcProvider::lastIssued()['access_token']], $request['headers']['authorization'] ?? null, $request['url']);
        }
    }

    public function testARequestThatRefreshedNothingRenewsNothing(): void
    {
        $before = count(StubIdentityApi::requests());

        $this->browser->request('GET', self::APP . '/');

        self::assertNotContains(StubIdentityApi::SESSION, array_column(array_slice(StubIdentityApi::requests(), $before), 'url'));
    }

    public function testAFailedRenewalIsAWarningAndKeepsTheLogin(): void
    {
        self::expireAccessToken($this->sessionId);
        StubIdentityApi::answer('PUT', StubIdentityApi::SESSION, StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service Unavailable', 'status' => 503]));

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, array_filter(CapturedLog::messages('warning'), static fn(string $message): bool => str_starts_with($message, 'identity did not renew the session after')));
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseIsSuccessful();
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
    }
}
