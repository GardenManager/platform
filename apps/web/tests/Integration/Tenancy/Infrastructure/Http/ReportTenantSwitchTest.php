<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Web\Authentication\Infrastructure\Security\RenewUserAfterRefresh;
use GardenManager\Web\Kernel;
use GardenManager\Web\Tenancy\Infrastructure\Http\ReportTenantSwitch;
use GardenManager\Web\Tenancy\Infrastructure\Http\TenantAccessGate;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * One report to identity for each page that opens another tenant than the last one, after its response.
 */
#[CoversClass(ReportTenantSwitch::class)]
#[CoversClass(TenantAccessGate::class)]
#[CoversClass(LastUsedTenant::class)]
#[CoversClass(RenewUserAfterRefresh::class)]
final class ReportTenantSwitchTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string KEY = LastUsedTenant::PREFIX . self::PRINCIPAL_ID;
    private const string NORTH = StubIdentityApi::TENANT_ID;
    private const string SUSPENDED = '01JF3Q7X8Y9Z0A1B2C3D4E5FBN';
    private const string EAST = '01JF3Q7X8Y9Z0A1B2C3D4E5FCP';
    private const string FOREIGN = '01JF3Q7X8Y9Z0A1B2C3D4E5FDQ';

    private KernelBrowser $browser;
    private Redis $redis;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->redis = Valkey::connect();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubIdentityApi::tenants([
            ['id' => self::NORTH, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::SUSPENDED, 'name' => 'South plots', 'status' => 'suspended'],
            ['id' => self::EAST, 'name' => 'East plots', 'status' => 'active'],
        ]);
        self::signIn($this->browser);
        CapturedLog::clear();
    }

    public function testEachPageOfAnotherTenantThanTheLastOneIsReportedOnce(): void
    {
        $this->open(self::NORTH);
        self::assertSame([self::NORTH], self::reported(), 'the first tenant of the user, whose last one nobody knows');

        $this->open(self::NORTH);
        $this->open(self::NORTH . '/settings');
        self::assertSame([self::NORTH], self::reported(), 'further pages of the same tenant');

        $this->open(self::EAST . '/settings');
        $this->open(self::EAST);
        $this->open(self::NORTH);
        self::assertSame([self::NORTH, self::EAST, self::NORTH], self::reported());
    }

    public function testAPageWithoutATenantReportsNothingAndKeepsTheLastTenant(): void
    {
        $this->open(self::NORTH);
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseIsSuccessful();
        $this->open(self::NORTH);

        self::assertSame([self::NORTH], self::reported());
    }

    public function testAPrefetchedPageIsReportedWhenTheUserOpensAPageOfTheTenant(): void
    {
        $this->open(self::NORTH);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST, server: ['HTTP_X_SEC_PURPOSE' => 'prefetch', 'HTTP_REFERER' => self::APP . '/t/' . self::NORTH]);
        self::assertResponseIsSuccessful();
        self::assertSame([self::NORTH], self::reported());

        $this->open(self::EAST);
        self::assertSame([self::NORTH, self::EAST], self::reported());
    }

    public function testAPrefetchFromAnOpenPageOfTheTenantIsReportedSinceTurboShowsItOnTheClick(): void
    {
        $this->open(self::EAST);
        $this->open(self::NORTH);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST . '/settings', server: ['HTTP_X_SEC_PURPOSE' => 'prefetch', 'HTTP_REFERER' => self::APP . '/t/' . self::EAST]);

        self::assertResponseIsSuccessful();
        self::assertSame([self::EAST, self::NORTH, self::EAST], self::reported());
    }

    #[TestWith([self::FOREIGN], 'not a tenant of the user')]
    #[TestWith([self::SUSPENDED], 'suspended')]
    public function testATenantThatDoesNotLetTheUserInIsNotReported(string $tenant): void
    {
        $this->browser->request('GET', self::APP . '/t/' . $tenant);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertSame([], self::reported());
    }

    public function testThePageOpensWhenTheReportFails(): void
    {
        StubIdentityApi::answer('POST', StubIdentityApi::enteredTenant(self::EAST), StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service Unavailable', 'status' => 503]));

        $this->open(self::EAST);

        self::assertSelectorTextSame('[data-test="tenant-name"]', 'East plots');
        self::assertSame([self::EAST], self::reported());
        self::assertCount(1, self::warnings());
        $this->open(self::EAST . '/settings');
        self::assertSame([self::EAST], self::reported(), 'the switch is over and not reported again');
    }

    public function testThePageOpensWhenIdentityDoesNotAnswerTheReport(): void
    {
        StubIdentityApi::answer('POST', StubIdentityApi::enteredTenant(self::EAST), new MockResponse(info: ['error' => 'Connection refused']));

        $this->open(self::EAST);

        self::assertCount(1, self::warnings());
    }

    public function testTheReportFollowsTheResponse(): void
    {
        $kernel = self::getContainer()->get(KernelInterface::class);
        self::assertInstanceOf(Kernel::class, $kernel);
        $session = $this->browser->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($session);
        $request = Request::create(self::APP . '/t/' . self::EAST, cookies: ['MOCKSESSID' => $session->getValue()]);

        $response = $kernel->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], self::reported());

        $kernel->terminate($request, $response);
        self::assertSame([self::EAST], self::reported());
    }

    public function testTheReportIsInTheTraceOfThePage(): void
    {
        $spans = RecordedSpans::start();
        try {
            $this->open(self::EAST);
            $traces = array_values(array_unique(array_map(static fn(SpanDataInterface $span): string => $span->getContext()->getTraceId(), $spans->spans())));
        } finally {
            $spans->stop();
        }

        self::assertCount(1, $traces);
        $report = array_first(array_filter(StubIdentityApi::requests(), static fn(array $request): bool => StubIdentityApi::enteredTenant(self::EAST) === $request['url'])) ?? self::fail('no report');
        self::assertStringStartsWith('00-' . $traces[0] . '-', $report['headers']['traceparent'][0] ?? '');
    }

    public function testTheRenewalAfterARefreshOfTheTokensFollowsTheReport(): void
    {
        $sessionId = $this->browser->getRequest()->getSession()->getId();
        $this->redis->setex(self::KEY, 600, self::NORTH);
        $before = count(StubIdentityApi::requests());
        self::expireAccessToken($sessionId);

        $this->open(self::EAST);

        $calls = array_map(static fn(array $request): string => $request['method'] . ' ' . $request['url'], array_slice(StubIdentityApi::requests(), $before));
        self::assertSame(['POST ' . StubIdentityApi::enteredTenant(self::EAST), 'PUT ' . StubIdentityApi::SESSION], array_slice($calls, -2));
    }

    public function testAValueThatValkeyRefusesIsNoSwitch(): void
    {
        $this->redis->hSet(self::KEY, 'field', 'value');

        $this->open(self::EAST);
        $this->open(self::EAST);

        self::assertSame([], self::reported());
    }

    private function open(string $path): void
    {
        $this->browser->request('GET', self::APP . '/t/' . $path);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return list<string> the tenants reported, in the order of the reports
     */
    private static function reported(): array
    {
        return array_map(static fn(string $url): string => basename(dirname($url, 2)), StubIdentityApi::reportedSwitches());
    }

    /**
     * @return array<int, string>
     */
    private static function warnings(): array
    {
        return array_filter(CapturedLog::messages('warning'), static fn(string $message): bool => str_starts_with($message, 'identity did not record the switch of the tenant: '));
    }
}
