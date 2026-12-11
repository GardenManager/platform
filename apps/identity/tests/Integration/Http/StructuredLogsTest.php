<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use GardenManager\Platform\Observability\Log\RedactingProcessor;
use GardenManager\Platform\Observability\Log\SecurityTokenPrincipalId;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What identity writes to the standard output for the requests of web: the lines the JSON lines handler writes,
 * captured in the test environment.
 */
#[CoversClass(CorrelationProcessor::class)]
#[CoversClass(SecurityTokenPrincipalId::class)]
#[CoversClass(RedactingProcessor::class)]
#[CoversClass(JsonLinesHandler::class)]
final class StructuredLogsTest extends WebTestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string ALICE = '0b1f6c2e-5d4a-4e3b-8c7d-9a1e2f3b4c5d';
    private const string ALICE_PRINCIPAL_ID = 'fe217bf0-b015-58f6-9a73-8385a26fd1e8';
    private const string BOB = '7d2a4c1e-9b3f-4e8a-b5c6-1f0e2d3c4b5a';
    private const string BOB_PRINCIPAL_ID = '58b64dc5-2088-5180-bce0-5641dab4f00c';

    private KernelBrowser $client;
    private RecordedSpans $spans;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->spans = RecordedSpans::start();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        parent::tearDown();
    }

    public function testEveryLineOfARequestIsJsonWithTheTraceOfWebAndThePrincipalOfTheAccessToken(): void
    {
        $token = StubOidcProvider::accessToken(self::ALICE, ['name' => 'Alice Example']);

        $this->request('POST', '/v1/me/session', $token);

        self::assertResponseIsSuccessful();
        $records = CapturedLog::records();
        self::assertNotSame([], $records);
        $spanIds = array_map(static fn($span): string => $span->getSpanId(), $this->spans->spans());
        foreach ($records as $record) {
            foreach (['trace_id', 'span_id', 'tenant_id', 'principal_id'] as $field) {
                self::assertArrayHasKey($field, $record);
            }
            self::assertSame(self::TRACE_ID, $record['trace_id']);
            self::assertContains($record['span_id'], $spanIds);
            self::assertNull($record['tenant_id']);
            self::assertContains($record['principal_id'], [null, self::ALICE_PRINCIPAL_ID]);
        }
        self::assertNull($records[0]['principal_id'], 'nothing is authenticated before the firewall');
        self::assertContains(self::ALICE_PRINCIPAL_ID, array_column($records, 'principal_id'));
        self::assertStringNotContainsString($token, CapturedLog::output());
    }

    public function testConsecutiveRequestsOfDifferentPrincipalsOnOneKernelLogTheirOwnPrincipal(): void
    {
        $this->client->disableReboot();

        $this->request('POST', '/v1/me/session', StubOidcProvider::accessToken(self::ALICE));
        $alice = array_column(CapturedLog::records(), 'principal_id');
        CapturedLog::clear();
        $this->request('POST', '/v1/me/session', StubOidcProvider::accessToken(self::BOB));
        $bob = array_column(CapturedLog::records(), 'principal_id');
        CapturedLog::clear();
        $this->request('GET', '/v1/me');
        $anonymous = array_column(CapturedLog::records(), 'principal_id');

        self::assertContains(self::ALICE_PRINCIPAL_ID, $alice);
        self::assertContains(self::BOB_PRINCIPAL_ID, $bob);
        self::assertNotContains(self::ALICE_PRINCIPAL_ID, $bob);
        self::assertNull($bob[0], 'the first line of the next request knows no principal yet');
        self::assertResponseStatusCodeSame(401);
        self::assertNotSame([], $anonymous);
        self::assertSame([], array_filter($anonymous, static fn(mixed $principal): bool => null !== $principal), 'a request without a token names no principal');
    }

    public function testALogCallWithAnAccessTokenInItsContextWritesARedactedValue(): void
    {
        $token = StubOidcProvider::accessToken(self::ALICE);
        $this->request('GET', '/v1/me', $token);
        $logger = self::getContainer()->get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $logger);
        CapturedLog::clear();

        $logger->info('Received {access_token}.', ['access_token' => $token, 'headers' => ['Authorization' => 'Bearer ' . $token], 'detail' => 'the token ' . $token]);

        self::assertStringNotContainsString($token, CapturedLog::output());
        $records = CapturedLog::records();
        self::assertCount(1, $records);
        self::assertSame('Received [redacted].', $records[0]['message'] ?? null);
        self::assertSame(['access_token' => '[redacted]', 'headers' => ['Authorization' => '[redacted]'], 'detail' => 'the token [redacted]'], $records[0]['context'] ?? null);
    }

    private function request(string $method, string $uri, ?string $accessToken = null): void
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_TRACEPARENT' => '00-' . self::TRACE_ID . '-00f067aa0ba902b7-01'];
        if (null !== $accessToken) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        }
        $this->client->request($method, $uri, server: $server);
    }
}
