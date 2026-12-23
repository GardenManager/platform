<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Example\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\CreateExampleProcessor;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\ExampleProvider;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\ExampleResource;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CreateExampleProcessor::class)]
#[CoversClass(ExampleProvider::class)]
#[CoversClass(ExampleResource::class)]
#[CoversClass(Example::class)]
final class ExampleApiTest extends WebTestCase
{
    private ?RecordedSpans $spans = null;

    /**
     * Creating an example writes its audit event, which needs the span of the request.
     */
    protected function setUp(): void
    {
        $this->spans = RecordedSpans::start();
    }

    protected function tearDown(): void
    {
        $this->spans?->stop();
        $this->spans = null;
        parent::tearDown();
    }

    public function testCreatesAnExampleAndReadsItBack(): void
    {
        $client = self::createClient();
        $tenantId = (string) new Ulid();

        $created = $this->post($client, '/v1/tenants/' . $tenantId . '/examples', '{"name": "Rose bed"}');

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame($tenantId, $created['tenantId'] ?? null);
        self::assertSame('Rose bed', $created['name'] ?? null);
        self::assertIsString($created['id'] ?? null);
        self::assertTrue(Ulid::isValid($created['id'], Ulid::FORMAT_BASE_32));

        $client->request('GET', '/v1/tenants/' . $tenantId . '/examples/' . $created['id']);

        self::assertResponseIsSuccessful();
        self::assertSame($created, $this->json($client));
    }

    public function testARepeatedRequestAnswersTheExampleThatTheFirstOneCreated(): void
    {
        $client = self::createClient();
        $uri = '/v1/tenants/' . new Ulid() . '/examples';

        $created = $this->post($client, $uri, '{"name": "Rose bed"}', 'key-1');
        self::assertResponseStatusCodeSame(201);
        self::assertSame($created, $this->post($client, $uri, '{"name": "Rose bed"}', 'key-1'));
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertSame('idempotency-key-reused', $this->post($client, $uri, '{"name": "Herb bed"}', 'key-1')['type'] ?? null);

        $client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{"name": "Rose bed"}');
        self::assertResponseStatusCodeSame(400);
        self::assertSame('idempotency-key-missing', $this->json($client)['type'] ?? null);
    }

    public function testCreatingAnExampleRecordsItsAuditEventInItsTenant(): void
    {
        $client = self::createClient();
        $tenantId = new Ulid();

        $created = $this->post($client, '/v1/tenants/' . $tenantId . '/examples', '{"name": "Rose bed"}');
        self::assertIsString($created['id'] ?? null);

        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(Connection::class, $connection);
        $context->reset();
        $context->enter($tenantId);
        $payloads = $transaction->run(static fn(): array => $connection->fetchFirstColumn('SELECT payload FROM outbox WHERE type = ?', [AuditEmitter::TYPE]), readOnly: true);
        $context->reset();
        self::assertCount(1, $payloads);
        self::assertIsString($payloads[0]);
        $event = json_decode($payloads[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertSame([
            'action' => 'create',
            'resourceType' => 'skeleton.example',
            'resourceId' => Ulid::fromString($created['id'])->toRfc4122(),
            'before' => [],
            'after' => ['name' => 'Rose bed', 'parent' => null],
        ], $event['data'] ?? null);
    }

    public function testAnExampleOfAnotherTenantIsAProblem(): void
    {
        $client = self::createClient();
        $created = $this->post($client, '/v1/tenants/' . new Ulid() . '/examples', '{"name": "Rose bed"}');
        self::assertIsString($created['id'] ?? null);

        $client->request('GET', '/v1/tenants/' . new Ulid() . '/examples/' . $created['id']);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('example-not-found', $this->json($client)['type'] ?? null);
    }

    public function testABlankNameFailsValidation(): void
    {
        $client = self::createClient();

        $problem = $this->post($client, '/v1/tenants/' . new Ulid() . '/examples', '{"name": ""}');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame(['name'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testMalformedJsonIsABadRequest(): void
    {
        $client = self::createClient();

        $problem = $this->post($client, '/v1/tenants/' . new Ulid() . '/examples', '{"name": ');

        self::assertResponseStatusCodeSame(400);
        self::assertSame('bad-request', $problem['type'] ?? null);
    }

    public function testATenantThatIsNotAUlidMatchesNoRoute(): void
    {
        $client = self::createClient();

        $client->request('GET', '/v1/tenants/42/examples/' . new Ulid());

        self::assertResponseStatusCodeSame(404);
        self::assertSame('not-found', $this->json($client)['type'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function post(KernelBrowser $client, string $uri, string $body, ?string $key = null): array
    {
        $client->request('POST', $uri, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => $key ?? Uuid::v4()->toRfc4122(),
        ], content: $body);

        return $this->json($client);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
