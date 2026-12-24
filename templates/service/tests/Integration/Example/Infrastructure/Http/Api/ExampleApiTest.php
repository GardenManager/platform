<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Example\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\CreateExampleProcessor;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\ExampleProvider;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\ExampleResource;
use GardenManager\Skeleton\Tests\Fixture\Http\ApiRequests;
use GardenManager\Skeleton\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Skeleton\Tests\Fixture\Http\TestUser;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(CreateExampleProcessor::class)]
#[CoversClass(ExampleProvider::class)]
#[CoversClass(ExampleResource::class)]
#[CoversClass(Example::class)]
final class ExampleApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private Ulid $tenant;
    private TestUser $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->tenant = new Ulid();
        $this->owner = TestUser::ownerOf(self::getContainer(), $this->tenant);
    }

    public function testTheOwnerOfATenantCreatesAnExampleAndAMemberReadsIt(): void
    {
        $member = TestUser::memberOf(self::getContainer(), $this->tenant);

        $created = $this->create('{"name": "Rose bed"}');

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame((string) $this->tenant, $created['tenantId'] ?? null);
        self::assertSame('Rose bed', $created['name'] ?? null);
        self::assertIsString($created['id'] ?? null);
        self::assertTrue(Ulid::isValid($created['id'], Ulid::FORMAT_BASE_32));
        foreach ([$this->owner, $member] as $user) {
            self::assertSame($created, self::call($this->client, 'GET', $this->examples() . '/' . $created['id'], $user->accessToken));
            self::assertResponseIsSuccessful();
        }
    }

    public function testAMemberWithoutThePermissionCreatesNothing(): void
    {
        $member = TestUser::memberOf(self::getContainer(), $this->tenant);

        $problem = self::call($this->client, 'POST', $this->examples(), $member->accessToken, '{"name": "Rose bed"}');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('permission-denied', $problem['type'] ?? null);
    }

    public function testARepeatedRequestAnswersTheExampleThatTheFirstOneCreated(): void
    {
        $created = $this->create('{"name": "Rose bed"}', 'key-1');
        self::assertResponseStatusCodeSame(201);
        self::assertSame($created, $this->create('{"name": "Rose bed"}', 'key-1'));
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertSame('idempotency-key-reused', $this->create('{"name": "Herb bed"}', 'key-1')['type'] ?? null);

        $problem = $this->create('{"name": "Rose bed"}', null);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('idempotency-key-missing', $problem['type'] ?? null);
    }

    public function testCreatingAnExampleRecordsItsAuditEventInItsTenant(): void
    {
        $created = $this->create('{"name": "Rose bed"}');
        self::assertIsString($created['id'] ?? null);

        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(Connection::class, $connection);
        $context->reset();
        $context->enter($this->tenant);
        $payloads = $transaction->run(static fn(): array => $connection->fetchFirstColumn('SELECT payload FROM outbox WHERE type = ?', [AuditEmitter::TYPE]), readOnly: true);
        $context->reset();
        self::assertCount(1, $payloads);
        self::assertIsString($payloads[0]);
        $event = json_decode($payloads[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertSame((string) $this->owner->principal, $event['actor'] ?? null);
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
        $elsewhere = new Ulid();
        $created = self::call($this->client, 'POST', $this->examples($elsewhere), TestUser::ownerOf(self::getContainer(), $elsewhere)->accessToken, '{"name": "Rose bed"}');
        self::assertIsString($created['id'] ?? null);

        $problem = self::call($this->client, 'GET', $this->examples() . '/' . $created['id'], $this->owner->accessToken);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('example-not-found', $problem['type'] ?? null);
    }

    public function testABlankNameFailsValidation(): void
    {
        $problem = $this->create('{"name": ""}');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame(['name'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testMalformedJsonIsABadRequest(): void
    {
        $problem = $this->create('{"name": ');

        self::assertResponseStatusCodeSame(400);
        self::assertSame('bad-request', $problem['type'] ?? null);
    }

    public function testATenantThatIsNotAUlidMatchesNoRoute(): void
    {
        $problem = self::call($this->client, 'GET', '/v1/tenants/42/examples/' . new Ulid(), $this->owner->accessToken);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('not-found', $problem['type'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function create(string $json, ?string $key = ''): array
    {
        return self::call($this->client, 'POST', $this->examples(), $this->owner->accessToken, $json, '' === $key ? [] : [IdempotencyKeys::HEADER => $key]);
    }

    private function examples(?Ulid $tenant = null): string
    {
        return sprintf('/v1/tenants/%s/examples', $tenant ?? $this->tenant);
    }
}
