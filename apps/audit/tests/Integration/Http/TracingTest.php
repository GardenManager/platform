<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\Http;

use GardenManager\Audit\Kernel;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The spans the service records: a request continues the trace of its traceparent, and its command and queries are
 * spans of the same trace.
 */
#[CoversClass(Kernel::class)]
final class TracingTest extends WebTestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT_ID = '00f067aa0ba902b7';

    private KernelBrowser $client;
    private RecordedSpans $spans;
    private Ulid $tenant;
    private TestUser $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->tenant = new Ulid();
        $this->user = TestUser::create();
        TestUser::member(self::getContainer(), $this->user->principal, $this->tenant);
        $this->spans = RecordedSpans::start();
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        parent::tearDown();
    }

    public function testARequestContinuesTheTraceItCarriesWithItsCommandAndQueries(): void
    {
        $this->client->request('POST', '/v1/tenants/' . $this->tenant . '/outbox-probe', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->user->accessToken,
            'HTTP_TRACEPARENT' => '00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01',
        ]);

        self::assertResponseIsSuccessful();
        $sample = Ulid::fromString((string) $this->client->getResponse()->getContent());
        $spans = $this->spans->spans();
        $servers = array_values(array_filter($spans, static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        self::assertCount(1, $servers);
        self::assertSame(self::PARENT_ID, $servers[0]->getParentSpanId());
        $names = array_map(static fn(SpanDataInterface $span): string => $span->getName(), $spans);
        self::assertNotSame([], array_filter($names, static fn(string $name): bool => str_starts_with($name, 'DISPATCH ')), 'the command is a span');
        $queries = array_filter($spans, static fn(SpanDataInterface $span): bool => null !== $span->getAttributes()->get('db.query.text'));
        self::assertNotSame([], $queries, 'the queries are spans');
        foreach ($spans as $span) {
            self::assertSame(self::TRACE_ID, $span->getTraceId());
        }
        self::assertStringNotContainsString($this->user->accessToken, $this->spans->dump());
        self::assertStringNotContainsString($sample->toRfc4122(), $this->spans->dump(), 'the parameters of a query are not recorded');
        self::assertStringNotContainsString($sample->toBase32(), $this->spans->dump(), 'the parameters of a query are not recorded');
    }

    public function testTheHealthEndpointsAreNotRecorded(): void
    {
        $this->client->request('GET', '/health/live');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->spans->spans());
    }
}
