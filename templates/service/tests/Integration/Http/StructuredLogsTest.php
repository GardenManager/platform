<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Skeleton\Kernel;
use GardenManager\Skeleton\Tests\Fixture\Http\TestUser;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The logs of the service: a JSON line on the standard output, captured in the test environment, and an OTLP log
 * record of the same trace for every record.
 */
#[CoversClass(Kernel::class)]
final class StructuredLogsTest extends WebTestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string ACCESS_TOKEN = 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJhbGljZSJ9.c2lnbmF0dXJlLW9mLXRoZS10b2tlbg';

    private KernelBrowser $client;
    private RecordedSpans $spans;
    private RecordedLogs $logs;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->spans = RecordedSpans::start();
        $this->logs = RecordedLogs::start();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->logs->stop();
        $this->spans->stop();
        parent::tearDown();
    }

    public function testEveryLineOfARequestIsJsonWithTheFourFieldsAndEveryRecordReachesOtlpInItsTrace(): void
    {
        $tenant = (string) new Ulid();
        $user = TestUser::ownerOf(self::getContainer(), Ulid::fromString($tenant));
        $this->client->request('POST', '/v1/tenants/' . $tenant . '/examples', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $user->accessToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => Uuid::v4()->toRfc4122(),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_TRACEPARENT' => '00-' . self::TRACE_ID . '-00f067aa0ba902b7-01',
        ], content: '{"name": "Rose bed"}');

        self::assertResponseStatusCodeSame(201);
        $records = CapturedLog::records();
        self::assertNotSame([], $records);
        foreach ($records as $record) {
            foreach (['trace_id', 'span_id', 'tenant_id', 'principal_id'] as $field) {
                self::assertArrayHasKey($field, $record);
            }
            self::assertSame(self::TRACE_ID, $record['trace_id']);
            self::assertIsString($record['span_id']);
            self::assertContains($record['tenant_id'], [null, $tenant]);
            self::assertContains($record['principal_id'], [null, $user->principal->id]);
        }
        self::assertNull($records[0]['tenant_id'], 'the tenant is resolved after routing');
        self::assertContains($tenant, array_column($records, 'tenant_id'));
        self::assertNull($records[0]['principal_id'], 'nothing is authenticated before the firewall');
        self::assertContains($user->principal->id, array_column($records, 'principal_id'));
        self::assertStringNotContainsString($user->accessToken, CapturedLog::output());
        $exported = $this->logs->records();
        self::assertSame(array_column($records, 'message'), array_map(static fn($record): mixed => $record->getBody(), $exported));
        foreach ($exported as $record) {
            self::assertSame(self::TRACE_ID, $record->getSpanContext()?->getTraceId());
        }
    }

    public function testAHealthCheckWritesNothing(): void
    {
        $this->client->request('GET', '/health/live');

        self::assertResponseIsSuccessful();
        self::assertSame([], CapturedLog::lines());
        self::assertSame([], $this->logs->records());
    }

    public function testALogCallWithAnAccessTokenInItsContextWritesARedactedValue(): void
    {
        $logger = self::getContainer()->get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->warning('Refused {access_token}.', ['access_token' => self::ACCESS_TOKEN, 'authorization' => 'Bearer ' . self::ACCESS_TOKEN]);

        self::assertStringNotContainsString(self::ACCESS_TOKEN, CapturedLog::output());
        $records = CapturedLog::records();
        self::assertCount(1, $records);
        self::assertSame('Refused [redacted].', $records[0]['message'] ?? null);
        self::assertSame(['access_token' => '[redacted]', 'authorization' => '[redacted]'], $records[0]['context'] ?? null);
    }
}
