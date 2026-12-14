<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Identity\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Observability\Trace\TraceParent;
use GardenManager\Web\Authentication\Infrastructure\Security\StartSessionOnLogin;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionAccessTokenSource;
use GardenManager\Web\Home\Infrastructure\Http\LandingController;
use GardenManager\Web\Identity\Application\View\CurrentUser;
use GardenManager\Web\Identity\Infrastructure\Http\HttpIdentityApi;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The calls of web to identity through the scoped client identity.client, against StubIdentityApi.
 */
#[CoversClass(HttpIdentityApi::class)]
#[CoversClass(CurrentUser::class)]
#[CoversClass(StartSessionOnLogin::class)]
#[CoversClass(LandingController::class)]
#[CoversClass(SessionAccessTokenSource::class)]
#[CoversClass(BearerTokenHttpClient::class)]
final class HttpIdentityApiTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    /** UUIDv5 of SUBJECT in the CELL_NAMESPACE of .env.test. */
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string INCOMING = '00-' . self::TRACE_ID . '-00f067aa0ba902b7-01';
    /** The mock session storage of the test environment names its cookie so. */
    private const string SESSION_COOKIE = 'MOCKSESSID';

    private KernelBrowser $browser;
    private RecordedSpans $spans;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice From Identity', 'alice@example.com');
        $this->spans = RecordedSpans::start();
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        parent::tearDown();
    }

    public function testTheLoginHookAndTheLandingPageCallIdentityWithTheAccessTokenOfTheSessionAndATraceparent(): void
    {
        self::signIn($this->browser);

        $issued = StubOidcProvider::lastIssued();
        $requests = StubIdentityApi::requests();
        self::assertSame([['POST', StubIdentityApi::SESSION], ['GET', StubIdentityApi::MY_TENANTS], ['GET', StubIdentityApi::ME]], array_map(
            static fn(array $request): array => [$request['method'], $request['url']],
            $requests,
        ));
        $hook = $requests[0] ?? self::fail('identity received no request.');
        self::assertSame('', $hook['body']);
        self::assertArrayNotHasKey('content-type', $hook['headers']);
        $traceIds = [];
        foreach ($requests as $request) {
            self::assertSame(['Bearer ' . $issued['access_token']], $request['headers']['authorization'] ?? null);
            self::assertSame(['application/json, application/problem+json'], $request['headers']['accept'] ?? null);
            $traceParent = TraceParent::fromHeader($request['headers']['traceparent'][0] ?? '');
            self::assertNotNull($traceParent, 'no valid traceparent');
            self::assertTrue($traceParent->isSampled());
            self::assertArrayNotHasKey('tracestate', $request['headers']);
            self::assertStringNotContainsString($issued['id_token'], (string) json_encode($request));
            $traceIds[] = $traceParent->traceId;
        }
        self::assertCount(2, array_unique($traceIds), 'the login and the landing page are two requests, so two traces');
    }

    public function testOnOneKernelEachSessionCallsWithItsOwnTokenInATraceOfItsOwn(): void
    {
        $this->browser->disableReboot();
        self::signIn($this->browser);
        $first = StubOidcProvider::lastIssued()['access_token'];
        $firstSession = $this->browser->getCookieJar()->get(self::SESSION_COOKIE, '/', 'app.gm.localtest.me') ?? self::fail('No session cookie.');
        $this->browser->getCookieJar()->clear();
        StubOidcProvider::start('5a1c2e3d-4b5f-4a6e-9c7d-8e9f0a1b2c3d', 'Bob Example');
        self::signIn($this->browser);
        $second = StubOidcProvider::lastIssued()['access_token'];

        $this->browser->getCookieJar()->set($firstSession);
        $this->browser->request('GET', self::APP . '/');

        $calls = self::callsOfMe();
        self::assertSame(
            [['Bearer ' . $first], ['Bearer ' . $second], ['Bearer ' . $first]],
            array_map(static fn(array $request): ?array => $request['headers']['authorization'] ?? null, $calls),
        );
        $traceIds = array_map(static fn(array $request): string => TraceParent::fromHeader($request['headers']['traceparent'][0] ?? '')->traceId ?? '', $calls);
        self::assertCount(3, array_unique($traceIds));
    }

    public function testTheLandingPageShowsTheNameThatIdentityKeeps(): void
    {
        self::signIn($this->browser);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="signed-in-as"]', 'Signed in as Alice From Identity');
    }

    public function testWithoutADisplayNameTheLandingPageShowsThePrincipalId(): void
    {
        StubIdentityApi::start(self::PRINCIPAL_ID, null);

        self::signIn($this->browser);

        self::assertSelectorTextSame('[data-test="signed-in-as"]', 'Signed in as ' . self::PRINCIPAL_ID);
    }

    public function testAnIncomingTraceContextIsContinuedWithAParentIdOfItsOwnPerCall(): void
    {
        self::signIn($this->browser);

        $this->browser->request('GET', self::APP . '/', server: ['HTTP_TRACEPARENT' => self::INCOMING, 'HTTP_TRACESTATE' => 'vendor=value']);
        $this->browser->request('GET', self::APP . '/', server: ['HTTP_TRACEPARENT' => self::INCOMING]);

        $requests = array_slice(self::callsOfMe(), -2);
        $parentIds = [];
        foreach ($requests as $request) {
            $traceParent = TraceParent::fromHeader($request['headers']['traceparent'][0] ?? '');
            self::assertNotNull($traceParent);
            self::assertSame(self::TRACE_ID, $traceParent->traceId);
            self::assertNotSame('00f067aa0ba902b7', $traceParent->parentId);
            $parentIds[] = $traceParent->parentId;
        }
        self::assertSame([['vendor=value'], null], array_map(static fn(array $request): ?array => $request['headers']['tracestate'] ?? null, $requests));
        self::assertCount(2, array_unique($parentIds));
    }

    /**
     * The calls of GET /v1/me, which each landing page makes once.
     *
     * @return list<array{method: string, url: string, headers: array<string, list<string>>, body: string}>
     */
    private static function callsOfMe(): array
    {
        return array_values(array_filter(StubIdentityApi::requests(), static fn(array $request): bool => 'GET' === $request['method'] && StubIdentityApi::ME === $request['url']));
    }
}
