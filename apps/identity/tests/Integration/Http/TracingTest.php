<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Kernel;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The spans identity records for a request of web: the request continues the trace of its traceparent, and the
 * queries of the login hook are spans of the same trace.
 */
#[CoversClass(Kernel::class)]
final class TracingTest extends WebTestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT_ID = '00f067aa0ba902b7';

    private KernelBrowser $client;
    private RecordedSpans $spans;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->spans = RecordedSpans::start();
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        parent::tearDown();
    }

    public function testTheLoginHookContinuesTheTraceOfWebWithItsQueries(): void
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alice Example', 'email' => 'alice@example.com']);

        $this->client->request('POST', '/v1/me/session', server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_TRACEPARENT' => '00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01',
        ]);

        self::assertResponseIsSuccessful();
        $spans = $this->spans->spans();
        $servers = array_values(array_filter($spans, static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        self::assertCount(1, $servers);
        $server = $servers[0];
        self::assertSame('POST _api_/me/session_post', $server->getName());
        self::assertSame(self::TRACE_ID, $server->getTraceId());
        self::assertSame(self::PARENT_ID, $server->getParentSpanId());
        self::assertTrue($server->getParentContext()->isRemote());
        $queries = array_values(array_filter($spans, static fn(SpanDataInterface $span): bool => SpanKind::KIND_CLIENT === $span->getKind()
            && null !== $span->getAttributes()->get('db.query.text')));
        self::assertNotSame([], $queries, 'the login hook reads and writes app_user');
        foreach ($spans as $span) {
            self::assertSame(self::TRACE_ID, $span->getTraceId());
        }
        $dump = $this->spans->dump();
        self::assertStringNotContainsString($token, $dump);
        self::assertStringNotContainsString('alice@example.com', $dump, 'the parameters of a query are not recorded');
    }
}
