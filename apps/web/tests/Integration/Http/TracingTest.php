<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Observability\OpenTelemetry\DropUrlQuery;
use GardenManager\Platform\Observability\OpenTelemetry\SkipHealthChecks;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Observability\Trace\TraceParent;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The spans web records through the instrumentation of opentelemetry-auto-symfony and the setup of
 * platform-observability, against StubOidcProvider and StubIdentityApi.
 */
#[CoversClass(Telemetry::class)]
#[CoversClass(DropUrlQuery::class)]
#[CoversClass(SkipHealthChecks::class)]
final class TracingTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string UNSAMPLED = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00';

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

    public function testARequestAndItsCallsToIdentityAreOneTraceExportedWhenTheKernelTerminatesIt(): void
    {
        self::signIn($this->browser);
        $this->spans->clear();

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseIsSuccessful();
        $server = self::single($this->spans->spans(), SpanKind::KIND_SERVER);
        $clients = array_values(array_filter($this->spans->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_CLIENT === $span->getKind()));
        self::assertSame('GET home_landing', $server->getName());
        self::assertFalse($server->getParentContext()->isValid());
        // The cache of the tests forgets the origins of the provider with each kernel.
        self::assertSame([StubIdentityApi::MY_TENANTS, StubIdentityApi::ME, StubOidcProvider::DISCOVERY], array_map(static fn(SpanDataInterface $span): mixed => $span->getAttributes()->get(UrlAttributes::URL_FULL), $clients));
        foreach ($clients as $client) {
            self::assertSame($server->getTraceId(), $client->getTraceId());
            self::assertSame($server->getSpanId(), $client->getParentSpanId());
        }
        $client = $clients[1] ?? self::fail('no call of GET /v1/me');
        $headers = StubIdentityApi::lastRequest()['headers'];
        self::assertArrayHasKey('traceparent', $headers);
        self::assertCount(1, $headers['traceparent'], 'one traceparent header');
        $traceParent = TraceParent::fromHeader($headers['traceparent'][0]);
        self::assertNotNull($traceParent);
        self::assertSame($client->getTraceId(), $traceParent->traceId);
        self::assertSame($client->getSpanId(), $traceParent->parentId);
        self::assertTrue($traceParent->isSampled());
    }

    public function testConsecutiveRequestsAreSeparateTraces(): void
    {
        $this->browser->request('GET', self::APP . '/login/failed');
        $this->browser->request('GET', self::APP . '/login/failed');

        $servers = array_values(array_filter($this->spans->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        self::assertCount(2, $servers);
        [$first, $second] = $servers;
        self::assertNotSame($first->getTraceId(), $second->getTraceId());
        self::assertFalse($second->getParentContext()->isValid());
    }

    public function testAnUnsampledRequestLeavesNoContextToTheNextOne(): void
    {
        $this->browser->request('GET', self::APP . '/login/failed', server: ['HTTP_TRACEPARENT' => self::UNSAMPLED]);
        self::assertSame([], $this->spans->spans());

        $this->browser->request('GET', self::APP . '/login/failed');

        $server = self::single($this->spans->spans(), SpanKind::KIND_SERVER);
        self::assertFalse($server->getParentContext()->isValid());
        self::assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $server->getTraceId());
    }

    public function testARequestWhoseHandlingThrowsIsExportedWithoutATerminate(): void
    {
        $this->browser->catchExceptions(false);

        try {
            $this->browser->request('GET', self::APP . '/_components/no-such-page');
            self::fail('the request did not throw');
        } catch (NotFoundHttpException) {
        }

        $server = self::single($this->spans->spans(), SpanKind::KIND_SERVER);
        self::assertSame(StatusCode::STATUS_ERROR, $server->getStatus()->getCode());
    }

    public function testTheHealthEndpointsAreNotRecorded(): void
    {
        $this->browser->request('GET', self::APP . '/health/live');
        $this->browser->request('GET', self::APP . '/health/ready');

        self::assertSame([], $this->spans->spans());
    }

    public function testNoSpanCarriesATokenOrTheQueryOfTheCallback(): void
    {
        self::signIn($this->browser);

        $callback = array_values(array_filter(
            $this->spans->spans(),
            static fn(SpanDataInterface $span): bool => '/oidc/callback' === $span->getAttributes()->get(UrlAttributes::URL_PATH),
        ));
        self::assertCount(1, $callback);
        self::assertSame(self::APP . '/oidc/callback', $callback[0]->getAttributes()->get(UrlAttributes::URL_FULL));
        $dump = $this->spans->dump();
        self::assertStringNotContainsString('the-code', $dump);
        self::assertDoesNotMatchRegularExpression('/bearer\s/i', $dump);
        $tokens = StubOidcProvider::issuedTokens();
        self::assertNotSame([], $tokens);
        foreach ($tokens as $token) {
            self::assertStringNotContainsString($token, $dump);
        }
    }

    /**
     * @param list<SpanDataInterface> $spans
     */
    private static function single(array $spans, int $kind): SpanDataInterface
    {
        $matching = array_values(array_filter($spans, static fn(SpanDataInterface $span): bool => $kind === $span->getKind()));
        self::assertCount(1, $matching);

        return $matching[0];
    }
}
