<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The events of the Tenancy module in the outbox of identity_test, as the requests of the API write them: valid against
 * their schemas, with the tenant, the actor, the aggregate version and the traceparent of the request.
 */
#[CoversClass(OutboxTenancyEvents::class)]
final class OutboxTenancyEventsTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private const string TRACE = '0af7651916cd43dd8448eb211c80319c';
    private const string CALLER = 'b7ad6b7169203331';
    private const string EMAIL = 'jo@example.com';

    private KernelBrowser $client;
    private string $subject;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->subject = Uuid::v4()->toRfc4122();
        $this->token = StubOidcProvider::accessToken($this->subject, ['email' => self::EMAIL, 'email_verified' => true]);
        self::startSession($this->client, $this->token);
    }

    protected function tearDown(): void
    {
        FailAfterTenantInsert::$armed = false;
        self::selfSignUp(true);
        parent::tearDown();
    }

    public function testCreatingAnOrganizationWritesAFactOfTheCellWithoutATenant(): void
    {
        [$organization, $traceparent] = $this->traced('POST', '/v1/organizations', ['name' => 'Riverside Allotments']);

        $events = $this->events();
        self::assertCount(1, $events);
        $event = $this->assertEvent($events[0], OutboxTenancyEvents::ORGANIZATION_CREATED, null, $this->id($organization), $traceparent);
        self::assertEquals((object) ['personal' => false], $event->data);
    }

    public function testCreatingATenantWritesTheTenantAndThenTheOwnerMembershipOfItsCreatorInThatTenant(): void
    {
        $organizationId = $this->organization();

        [$tenant, $traceparent] = $this->traced('POST', sprintf('/v1/organizations/%s/tenants', $organizationId), ['name' => 'North plots']);

        $tenantId = $this->id($tenant);
        $events = array_slice($this->events(), 1);
        self::assertCount(2, $events);
        $created = $this->assertEvent($events[0], OutboxTenancyEvents::TENANT_CREATED, $tenantId, $tenantId, $traceparent);
        self::assertEquals((object) ['organizationId' => $organizationId, 'status' => 'active'], $created->data);
        $membership = $this->assertEvent($events[1], OutboxTenancyEvents::MEMBERSHIP_CREATED, $tenantId, Ulid::fromString($events[1]['aggregateid'])->toBase32(), $traceparent);
        self::assertEquals((object) ['userId' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner'], $membership->data);
        self::assertSame([['user_id' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf(Ulid::fromString($tenantId)->toRfc4122()));
    }

    public function testTheFirstSignUpWritesThePersonalOrganizationItsTenantAndTheOwnerMembershipAndARepeatedOneNothing(): void
    {
        [$organization, $traceparent] = $this->traced('POST', '/v1/me/sign-up');
        self::call($this->client, 'POST', '/v1/me/sign-up', $this->token);
        self::assertResponseStatusCodeSame(200);

        $events = $this->events();
        self::assertCount(3, $events);
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED, OutboxTenancyEvents::TENANT_CREATED, OutboxTenancyEvents::MEMBERSHIP_CREATED], array_column($events, 'type'));
        $personal = $this->assertEvent($events[0], OutboxTenancyEvents::ORGANIZATION_CREATED, null, $this->id($organization), $traceparent);
        self::assertEquals((object) ['personal' => true], $personal->data);
        $tenantId = Ulid::fromString($events[1]['aggregateid'])->toBase32();
        $this->assertEvent($events[1], OutboxTenancyEvents::TENANT_CREATED, $tenantId, $tenantId, $traceparent);
        $this->assertEvent($events[2], OutboxTenancyEvents::MEMBERSHIP_CREATED, $tenantId, Ulid::fromString($events[2]['aggregateid'])->toBase32(), $traceparent);
    }

    public function testGrantingAndRevokingAnAdminWriteFactsOfTheCellOfTheAdmin(): void
    {
        $organizationId = $this->organization();
        $other = Uuid::v4()->toRfc4122();
        self::startSession($this->client, StubOidcProvider::accessToken($other));
        $admin = sprintf('/v1/organizations/%s/admins/%s', $organizationId, self::principalIdOf($other)->toRfc4122());

        [, $granted] = $this->traced('PUT', $admin);
        [, $revoked] = $this->traced('DELETE', $admin);

        $events = array_slice($this->events(), 1);
        self::assertCount(2, $events);
        $aggregateId = Ulid::fromString($events[0]['aggregateid'])->toBase32();
        $data = (object) ['organizationId' => $organizationId, 'userId' => self::principalIdOf($other)->toRfc4122()];
        self::assertEquals($data, $this->assertEvent($events[0], OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED, null, $aggregateId, $granted)->data);
        self::assertEquals($data, $this->assertEvent($events[1], OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED, null, $aggregateId, $revoked, 2)->data);
    }

    public function testACommandThatFailsWritesNothing(): void
    {
        $organizationId = $this->organization();
        $refusals = [
            'an organization the principal does not administer' => [403, fn(): array => self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', new Ulid()), $this->token, ['name' => 'North plots'])],
            'a blank name' => [422, fn(): array => self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => ' '])],
            'a failure after the tenant was written' => [500, function () use ($organizationId): array {
                FailAfterTenantInsert::$armed = true;

                return self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => 'North plots']);
            }],
            'an email that is not verified' => [403, fn(): array => self::call($this->client, 'POST', '/v1/me/sign-up', StubOidcProvider::accessToken($this->subject, ['email' => self::EMAIL]))],
        ];
        foreach ($refusals as $case => [$status, $request]) {
            $request();
            self::assertSame($status, $this->client->getResponse()->getStatusCode(), $case);
            FailAfterTenantInsert::$armed = false;
        }
        self::selfSignUp(false);
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        self::call($this->client, 'POST', '/v1/organizations', $this->token, ['name' => 'Riverside Allotments']);
        self::assertResponseStatusCodeSame(403);

        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED], array_column($this->events(), 'type'));
    }

    public function testAReplayOfTheSameIdempotencyKeyWritesNoSecondEvent(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $first = self::createOrganization($this->client, $this->token, ['name' => 'Riverside Allotments'], ['Idempotency-Key' => $key]);
        $replay = self::call($this->client, 'POST', '/v1/organizations', $this->token, ['name' => 'Riverside Allotments'], ['Idempotency-Key' => $key]);
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertSame($first, $replay);
        $tenants = sprintf('/v1/organizations/%s/tenants', $this->id($first));
        $key = Uuid::v4()->toRfc4122();
        $tenant = self::call($this->client, 'POST', $tenants, $this->token, ['name' => 'North plots'], ['Idempotency-Key' => $key]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($tenant, self::call($this->client, 'POST', $tenants, $this->token, ['name' => 'North plots'], ['Idempotency-Key' => $key]));
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');

        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED, OutboxTenancyEvents::TENANT_CREATED, OutboxTenancyEvents::MEMBERSHIP_CREATED], array_column($this->events(), 'type'));
    }

    public function testNoEventCarriesTheEmailOrTheNamesTheSignUpTookFromIt(): void
    {
        self::call($this->client, 'POST', '/v1/me/sign-up', $this->token);
        self::assertResponseStatusCodeSame(200);
        $organization = TenancyRows::personalOrganizationsOf(self::principalIdOf($this->subject));
        self::assertSame(self::EMAIL, $organization[0]['name'] ?? null);
        self::assertSame(self::EMAIL, TenancyRows::tenantsOf($organization[0]['id'])[0]['name'] ?? null);

        $events = TenancyRows::eventsOf(self::principalIdOf($this->subject));
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED, OutboxTenancyEvents::TENANT_CREATED, OutboxTenancyEvents::MEMBERSHIP_CREATED, AccessAuditEmitter::PERMISSION_CHANGED, AuditEmitter::TYPE, AuditEmitter::TYPE], array_column($events, 'type'));
        foreach ($events as $event) {
            self::assertStringNotContainsString('@', $event['payload'], $event['type']);
        }
    }

    /**
     * Sends a request that continues the trace of a caller and answers its JSON with the traceparent of its server span.
     *
     * @param array<string, mixed>|null $json
     *
     * @return array{array<array-key, mixed>, string}
     */
    private function traced(string $method, string $uri, ?array $json = null): array
    {
        $this->recordedSpans()->clear();
        $answer = self::call($this->client, $method, $uri, $this->token, $json, ['traceparent' => sprintf('00-%s-%s-01', self::TRACE, self::CALLER)]);
        self::assertTrue($this->client->getResponse()->isSuccessful(), (string) $this->client->getResponse()->getContent());
        $servers = array_values(array_filter($this->recordedSpans()->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        self::assertCount(1, $servers);
        self::assertSame(self::CALLER, $servers[0]->getParentSpanId());

        return [$answer, sprintf('00-%s-%s-01', self::TRACE, $servers[0]->getSpanId())];
    }

    private function organization(): string
    {
        return $this->id(self::createOrganization($this->client, $this->token));
    }

    /**
     * @param array<array-key, mixed> $answer
     */
    private function id(array $answer): string
    {
        self::assertIsString($answer['id'] ?? null);

        return $answer['id'];
    }

    /**
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    private function events(): array
    {
        return TenancyRows::eventsOf(self::principalIdOf($this->subject), 'identity.events.v1');
    }

    /**
     * @param array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string} $row
     */
    private function assertEvent(array $row, string $type, ?string $tenantId, string $aggregateId, string $traceparent, int $version = 1): stdClass
    {
        // The outbox keeps the JSON text the emitter encoded, which the relay publishes unchanged.
        self::assertStringStartsWith('{"specversion":"1.0","type":"' . $type . '","source":"urn:gm:identity",', $row['payload']);
        $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 7) . '/contracts/events', $type)->assertProduced($event);
        self::assertSame([$type, 'identity.events.v1', explode('.', $type)[1] ?? '', $version, $traceparent], [$row['type'], $row['topic'], $row['aggregatetype'], $row['aggregate_version'], $row['traceparent']]);
        self::assertSame(null === $tenantId ? null : Ulid::fromString($tenantId)->toRfc4122(), $row['tenant_id']);
        if (null === $tenantId) {
            self::assertObjectNotHasProperty('tenant', $event);
        } else {
            self::assertSame($tenantId, $event->tenant ?? null);
        }
        self::assertSame(Ulid::fromString($aggregateId)->toRfc4122(), $row['aggregateid']);
        self::assertSame($row['aggregateid'], $event->subject ?? null);
        self::assertSame($version, $event->aggregateversion ?? null);
        self::assertSame('user:' . self::principalIdOf($this->subject)->toRfc4122(), $event->actor ?? null);
        self::assertSame($traceparent, $event->traceparent ?? null);
        self::assertObjectNotHasProperty('onbehalfof', $event);

        return $event;
    }
}
