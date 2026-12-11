<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\JsonLinesHandler;
use GardenManager\Platform\Observability\Log\RedactingProcessor;
use GardenManager\Platform\Observability\Log\SecurityTokenPrincipalId;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What web writes to the standard output while users sign in and see the landing page: the lines the JSON lines
 * handler writes, captured in the test environment.
 */
#[CoversClass(CorrelationProcessor::class)]
#[CoversClass(SecurityTokenPrincipalId::class)]
#[CoversClass(RedactingProcessor::class)]
#[CoversClass(JsonLinesHandler::class)]
final class StructuredLogsTest extends WebTestCase
{
    use SignsIn;

    private const string ALICE = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string ALICE_PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string BOB = '7d2a4c1e-9b3f-4e8a-b5c6-1f0e2d3c4b5a';
    private const string BOB_PRINCIPAL_ID = '58b64dc5-2088-5180-bce0-5641dab4f00c';

    private KernelBrowser $browser;
    private RecordedSpans $spans;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->spans = RecordedSpans::start();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        parent::tearDown();
    }

    public function testEveryLineOfALoginAndOfTheLandingPageIsJsonWithTheTraceSpanTenantAndPrincipalOfItsRequest(): void
    {
        $this->startAs(self::ALICE, self::ALICE_PRINCIPAL_ID);

        self::signIn($this->browser);
        $this->browser->request('GET', self::APP . '/');

        self::assertResponseIsSuccessful();
        $records = CapturedLog::records();
        self::assertNotSame([], $records);
        $spanIds = [];
        $traceIds = [];
        foreach ($this->spans->spans() as $span) {
            $spanIds[] = $span->getSpanId();
            $traceIds[] = $span->getTraceId();
        }
        foreach ($records as $record) {
            foreach (['trace_id', 'span_id', 'tenant_id', 'principal_id'] as $field) {
                self::assertArrayHasKey($field, $record);
            }
            self::assertContains($record['trace_id'], $traceIds, 'a line of a request names the trace of the request');
            self::assertContains($record['span_id'], $spanIds, 'a line of a request names a span of the request');
            self::assertNull($record['tenant_id']);
            self::assertContains($record['principal_id'], [null, self::ALICE_PRINCIPAL_ID]);
        }
        self::assertNull($records[0]['principal_id'], 'nothing is authenticated before the login');
        $login = self::single($records, 'Authenticator successful!');
        $context = $login['context'] ?? null;
        self::assertIsArray($context);
        self::assertSame('[redacted]', $context['token'] ?? null);
        $callback = array_filter($records, static fn(array $record): bool => ($login['trace_id'] ?? null) === $record['trace_id']);
        self::assertContains(self::ALICE_PRINCIPAL_ID, array_column($callback, 'principal_id'), 'the callback names the principal once it is authenticated');
        $output = CapturedLog::output();
        foreach (StubOidcProvider::issuedTokens() as $token) {
            self::assertStringNotContainsString($token, $output);
        }
        self::assertStringNotContainsString('the-code', $output, 'the code of the callback');
    }

    public function testTwoConsecutiveRequestsOfDifferentUsersOnOneKernelLogTheirOwnPrincipal(): void
    {
        $this->browser->disableReboot();
        $this->startAs(self::ALICE, self::ALICE_PRINCIPAL_ID);
        self::signIn($this->browser);
        CapturedLog::clear();
        $this->browser->request('GET', self::APP . '/');
        $alice = array_column(CapturedLog::records(), 'principal_id');

        $this->browser->restart();
        $this->startAs(self::BOB, self::BOB_PRINCIPAL_ID);
        CapturedLog::clear();
        self::signIn($this->browser);
        $this->browser->request('GET', self::APP . '/');
        $bob = array_column(CapturedLog::records(), 'principal_id');

        self::assertContains(self::ALICE_PRINCIPAL_ID, $alice);
        self::assertNotContains(self::BOB_PRINCIPAL_ID, $alice);
        self::assertContains(self::BOB_PRINCIPAL_ID, $bob);
        self::assertNotContains(self::ALICE_PRINCIPAL_ID, $bob);
        self::assertNull($bob[0], 'the first line of the next request knows no principal yet');
    }

    private function startAs(string $subject, string $principalId): void
    {
        StubOidcProvider::start($subject, 'Example User');
        StubIdentityApi::start($principalId, 'Example User');
    }

    /**
     * @param list<array<string, mixed>> $records
     *
     * @return array<string, mixed>
     */
    private static function single(array $records, string $message): array
    {
        $matches = array_values(array_filter($records, static fn(array $record): bool => $message === ($record['message'] ?? null)));
        self::assertCount(1, $matches, $message);

        return $matches[0];
    }
}
