<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\RateLimit\RateLimitMetrics;
use GardenManager\Web\Authentication\Infrastructure\Security\LimitLoginStarts;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginMetrics;
use GardenManager\Web\Error\Infrastructure\Http\ErrorPageRenderer;
use GardenManager\Web\Error\Infrastructure\Http\PresentApiFailures;
use GardenManager\Web\Error\Infrastructure\Http\PresentedApiFailure;
use GardenManager\Web\Error\Infrastructure\Presentation\ErrorTexts;
use GardenManager\Web\Error\Infrastructure\Presentation\PlatformProblemTypes;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The limits of a client address on the logins, the page of an invitation and the logouts, with a limit of 2 in Valkey.
 */
#[CoversClass(LimitLoginStarts::class)]
#[CoversClass(ErrorPageRenderer::class)]
#[CoversClass(ErrorTexts::class)]
#[CoversClass(PlatformProblemTypes::class)]
#[CoversClass(PresentApiFailures::class)]
#[CoversClass(PresentedApiFailure::class)]
final class RateLimitTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string TOKEN = 'q0Yw3v8Zk1nB5tR7uX9pL2mC4dF6gH8jK0sA1eI3oU5';
    private const string PROXY = '172.18.0.2';
    private const string TURBO_STREAM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';
    private const array LIMITS = ['LOGIN_STARTS_PER_ADDRESS_AND_MINUTE', 'LOGIN_CALLBACKS_PER_ADDRESS_AND_MINUTE', 'INVITATION_PAGES_PER_ADDRESS_AND_MINUTE', 'LOGOUTS_PER_ADDRESS_AND_MINUTE'];

    /** @var array<string, mixed> */
    private array $settings = [];
    private KernelBrowser $browser;
    private string $address;

    protected function setUp(): void
    {
        foreach ([...self::LIMITS, 'REDIS_URL'] as $name) {
            $this->settings[$name] = $_SERVER[$name] ?? null;
        }
        foreach (self::LIMITS as $name) {
            $_SERVER[$name] = $_ENV[$name] = '2';
        }
        $this->address = self::anyAddress();
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubIdentityApi::invitation(self::TOKEN);
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        foreach ($this->settings as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string}> the limiter and a request it counts
     */
    public static function limitedRequests(): iterable
    {
        yield 'the login route' => ['login-start', 'GET', '/login?target=/'];
        yield 'the start of oidc_login' => ['login-start', 'GET', '/oidc/start'];
        yield 'a page that needs a login' => ['login-start', 'GET', '/t/' . StubIdentityApi::TENANT_ID . '/members'];
        yield 'the return from the provider' => ['login-callback', 'GET', '/oidc/callback?state=unknown&code=the-code'];
        yield 'the link of an invitation' => ['invitation', 'GET', '/invitation?token=' . self::TOKEN];
        yield 'the page of an invitation' => ['invitation', 'GET', '/invitation'];
        yield 'a logout' => ['logout', 'POST', '/logout'];
    }

    #[DataProvider('limitedRequests')]
    public function testARequestOverTheLimitIsAPageWithTheTimeToWait(string $limiter, string $method, string $path): void
    {
        $this->assertPasses($method, $path);
        $this->assertPasses($method, $path);
        $metrics = RecordedMetrics::startInRequestWorker();
        try {
            $this->browser->restart();
            $refused = $this->request($method, $path);
            $points = $metrics->points(RateLimitMetrics::REQUESTS);
            $failedLogins = $metrics->points(LoginMetrics::FAILURES);
        } finally {
            $metrics->stop();
        }

        $this->assertRefused($refused);
        self::assertSame([], $refused->headers->getCookies(), 'a refused request starts no session');
        self::assertSame('no-referrer', $refused->headers->get('Referrer-Policy'), 'the URL may hold a token or a code');
        self::assertTrue($refused->headers->hasCacheControlDirective('no-store'));
        self::assertSame([['value' => 1, 'attributes' => ['limiter' => $limiter, 'outcome' => 'refused']]], $points);
        self::assertSame([], $failedLogins, 'a refused callback is no failed login');
        self::assertNotContains('Translation not found.', CapturedLog::messages());
        self::assertStringNotContainsString($this->address, CapturedLog::output());
        $this->address = self::anyAddress();
        $this->assertPasses($method, $path);
    }

    public function testEveryWayToStartALoginSharesALimitAndTheOthersHaveTheirOwn(): void
    {
        $this->assertPasses('GET', '/login');
        $this->assertPasses('GET', '/');

        $this->assertRefused($this->request('GET', '/oidc/start'));
        $this->assertPasses('GET', '/oidc/callback?state=unknown&code=the-code');
        $this->assertPasses('GET', '/invitation');
        $this->assertPasses('POST', '/logout');
        $this->assertPasses('GET', '/login/failed');
    }

    public function testAnExpiredPageThatTurboFetchesAsksForALoginWithoutCountingIt(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(401, $this->request('GET', '/', ['HTTP_X_TURBO_REQUEST_ID' => '0f7c1f4e-3f63-4d6a-9d0b-2f1a6f0f9d4e'])->getStatusCode());
        }

        $this->assertPasses('GET', '/');
    }

    public function testTwoInstancesShareTheCount(): void
    {
        $this->assertPasses('GET', '/login');
        self::ensureKernelShutdown();
        $second = self::createClient();
        $second->disableReboot();
        $first = $this->browser;
        $this->browser = $second;
        $this->assertPasses('GET', '/login');
        $this->browser = $first;

        self::assertNotSame($first->getKernel(), $second->getKernel());
        $this->assertRefused($this->request('GET', '/login'));
    }

    public function testAForwardedAddressOfAClientThatIsNoProxyChangesNothing(): void
    {
        foreach (['198.51.100.1', '198.51.100.2'] as $spoofed) {
            $this->assertPasses('GET', '/login', ['HTTP_X_FORWARDED_FOR' => $spoofed]);
        }

        $this->assertRefused($this->request('GET', '/login', ['HTTP_X_FORWARDED_FOR' => '198.51.100.3']));
        $this->assertRefused($this->request('GET', '/login', ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '198.51.100.4, ' . $this->address]));
        $this->assertPasses('GET', '/login', ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => self::anyAddress()]);
    }

    public function testAFormOfTurboGetsAToast(): void
    {
        $this->assertPasses('POST', '/invitation');
        $this->assertPasses('POST', '/invitation');

        $refused = $this->request('POST', '/invitation', ['HTTP_ACCEPT' => self::TURBO_STREAM]);

        self::assertSame([429, 'text/vnd.turbo-stream.html; charset=UTF-8'], [$refused->getStatusCode(), $refused->headers->get('Content-Type')]);
        self::assertMatchesRegularExpression('/Please try again in \d+ seconds?\./', (string) $refused->getContent());
        self::assertNotNull($refused->headers->get('Retry-After'));
    }

    public function testALimitOfIdentityIsTheSamePage(): void
    {
        // Other tests sign in from the address of the kernel browser.
        $this->browser->setServerParameter('REMOTE_ADDR', $this->address);
        self::signIn($this->browser);
        $this->request('GET', '/invitation?token=' . self::TOKEN);
        StubIdentityApi::answer('POST', StubIdentityApi::PREVIEW_INVITATION, StubIdentityApi::problem(429, ['type' => 'too-many-requests', 'title' => 'Too Many Requests', 'status' => 429], ['Retry-After' => '42']));

        $refused = $this->request('GET', '/invitation');

        self::assertSame([429, '42'], [$refused->getStatusCode(), $refused->headers->get('Retry-After')]);
        self::assertSame('Too many requests came from your account or your network. Please try again in 42 seconds.', $this->browser->getCrawler()->filter('[data-test=error-message]')->text());
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-test=user-menu]'), 'the page is in the app shell');
    }

    /**
     * Sessions are in Valkey too, so only a request that needs none succeeds.
     */
    #[DataProvider('limitedRequests')]
    public function testWithoutValkeyEveryRequestPassesTheLimit(string $limiter, string $method, string $path): void
    {
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://127.0.0.1:9';
        self::ensureKernelShutdown();
        $this->browser = self::createClient();

        for ($i = 0; $i < 3; ++$i) {
            self::assertNotContains($this->request($method, $path)->getStatusCode(), [429, 503]);
        }

        $passed = array_filter(CapturedLog::records(), static fn(array $record): bool => is_array($record['context'] ?? null) && ($record['context']['limiter'] ?? null) === $limiter);
        self::assertSame(['warning', 'warning', 'warning'], array_column($passed, 'level'));
    }

    /**
     * @param array<string, string> $server
     */
    private function assertPasses(string $method, string $path, array $server = []): void
    {
        $this->browser->restart();
        self::assertNotContains($this->request($method, $path, $server)->getStatusCode(), [429, 500, 503], $method . ' ' . $path);
    }

    private function assertRefused(Response $response): void
    {
        self::assertSame(429, $response->getStatusCode());
        $seconds = (int) $response->headers->get('Retry-After');
        self::assertGreaterThan(0, $seconds);
        self::assertLessThanOrEqual(60, $seconds);
        $page = $this->browser->getCrawler();
        self::assertSame('Too many requests', $page->filter('[data-test=error-title]')->text());
        self::assertSame(sprintf('Too many requests came from your account or your network. Please try again in %d second%s.', $seconds, 1 === $seconds ? '' : 's'), $page->filter('[data-test=error-message]')->text());
    }

    /**
     * @param array<string, string> $server
     */
    private function request(string $method, string $path, array $server = []): Response
    {
        $this->browser->request($method, self::APP . $path, server: $server + ['REMOTE_ADDR' => $this->address, 'HTTP_ORIGIN' => self::APP]);

        return $this->browser->getResponse();
    }

    /**
     * A public address that no other test counts by.
     */
    private static function anyAddress(): string
    {
        return sprintf('198.%d.%d.%d', random_int(18, 19), random_int(0, 255), random_int(1, 254));
    }
}
