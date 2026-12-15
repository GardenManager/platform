<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Domain\Entity;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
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
 * The audit events of the tenants and memberships of identity, as the requests of the API write them to the outbox of
 * identity_test: one per change, of the tenant it changed, with the actor and the trace of the request, the name of a
 * tenant masked, as a sign-up may name it after an email address, and none of an organization, which belongs to no tenant.
 */
#[CoversClass(Tenant::class)]
#[CoversClass(Membership::class)]
final class AuditedTenancyTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private const string EMAIL = 'jo@example.com';
    private const string MERGE_PATCH = 'application/merge-patch+json';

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

    public function testCreatingATenantRecordsTheCreationOfTheTenantAndOfItsOwnerMembershipInThatTenant(): void
    {
        $organizationId = $this->id(self::call($this->client, 'POST', '/v1/organizations', $this->token, ['name' => 'Riverside Allotments']));
        self::assertSame([], $this->audit());

        $this->recordedSpans()->clear();
        $tenantId = $this->id(self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => 'North plots']));

        $events = $this->audit();
        self::assertCount(2, $events);
        $tenant = $this->assertAudited($events[0], $tenantId);
        self::assertSame(['create', 'identity.tenant', Ulid::fromString($tenantId)->toRfc4122()], [$tenant->action, $tenant->resourceType, $tenant->resourceId]);
        self::assertEquals(new stdClass(), $tenant->before);
        $created = self::object($tenant->after);
        self::assertSame(['name', 'status', 'createdAt', 'organization'], array_keys((array) $created));
        self::assertSame([AuditEmitter::MASKED, 'active', $organizationId], [$created->name, $created->status, $created->organization]);
        $membership = $this->assertAudited($events[1], $tenantId);
        $memberships = TenancyRows::membershipsOf(Ulid::fromString($tenantId)->toRfc4122());
        self::assertSame([['user_id' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner']], $memberships);
        self::assertSame(['create', 'identity.membership'], [$membership->action, $membership->resourceType]);
        self::assertEquals(new stdClass(), $membership->before);
        $joined = self::object($membership->after);
        self::assertSame(['userId', 'role', 'createdAt'], array_keys((array) $joined));
        self::assertSame([self::principalIdOf($this->subject)->toRfc4122(), 'owner', $created->createdAt], [$joined->userId, $joined->role, $joined->createdAt]);
    }

    public function testRenamingATenantRecordsThatItsMaskedNameChangedAndNothingElse(): void
    {
        $tenantId = $this->tenant();

        $this->recordedSpans()->clear();
        $this->rename($tenantId, 'South plots');
        self::assertResponseStatusCodeSame(200);

        $events = array_slice($this->audit(), 2);
        self::assertCount(1, $events);
        $renamed = $this->assertAudited($events[0], $tenantId);
        self::assertEquals((object) [
            'action' => 'update',
            'resourceType' => 'identity.tenant',
            'resourceId' => Ulid::fromString($tenantId)->toRfc4122(),
            'before' => (object) ['name' => AuditEmitter::MASKED],
            'after' => (object) ['name' => AuditEmitter::MASKED],
        ], $renamed);
        self::assertStringNotContainsString('plots', $events[0]['payload']);
        $this->rename($tenantId, 'South plots');
        self::assertResponseStatusCodeSame(200);
        self::assertCount(3, $this->audit());
    }

    public function testACommandThatFailsRecordsNothing(): void
    {
        $organizationId = $this->id(self::call($this->client, 'POST', '/v1/organizations', $this->token, ['name' => 'Riverside Allotments']));
        FailAfterTenantInsert::$armed = true;
        self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => 'North plots']);
        self::assertResponseStatusCodeSame(500);
        FailAfterTenantInsert::$armed = false;
        $tenantId = $this->tenant();

        $this->rename($tenantId, ' ');
        self::assertResponseStatusCodeSame(422);

        self::assertSame(['identity.tenant', 'identity.membership'], array_map(static fn(array $event): mixed => self::object($event['event']->data ?? null)->resourceType, $this->audit()));
    }

    public function testASignUpRecordsItsTenantAndMembershipWithoutTheEmailItNamedThemAfter(): void
    {
        self::call($this->client, 'POST', '/v1/me/sign-up', $this->token);
        self::assertResponseStatusCodeSame(200);
        $organizationId = TenancyRows::personalOrganizationsOf(self::principalIdOf($this->subject))[0]['id'] ?? null;
        self::assertIsString($organizationId);
        self::assertSame(self::EMAIL, TenancyRows::tenantsOf($organizationId)[0]['name'] ?? null);

        $events = $this->audit();
        self::assertSame(['identity.tenant', 'identity.membership'], array_map(static fn(array $event): mixed => self::object($event['event']->data ?? null)->resourceType, $events));
        foreach ($events as $event) {
            self::assertStringNotContainsString('@', $event['payload']);
        }
    }

    /**
     * Checks an audit event against its contract and the request that wrote it, and answers its data.
     *
     * @param array{row: array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}, event: stdClass, payload: string} $event
     */
    private function assertAudited(array $event, string $tenantId): stdClass
    {
        new EventContract(dirname(__DIR__, 7) . '/contracts/events', AuditEmitter::TYPE)->assertProduced($event['event']);
        self::assertSame('audit.events.v1', $event['row']['topic']);
        self::assertSame(Ulid::fromString($tenantId)->toRfc4122(), $event['row']['tenant_id']);
        self::assertSame($tenantId, $event['event']->tenant);
        self::assertSame('user:' . self::principalIdOf($this->subject)->toRfc4122(), $event['event']->actor);
        $servers = array_values(array_filter($this->recordedSpans()->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        $server = end($servers);
        self::assertInstanceOf(SpanDataInterface::class, $server);
        self::assertIsString($event['event']->traceparent);
        self::assertStringStartsWith(sprintf('00-%s-%s-', $server->getTraceId(), $server->getSpanId()), $event['event']->traceparent);

        return self::object($event['event']->data ?? null);
    }

    private static function object(mixed $value): stdClass
    {
        self::assertInstanceOf(stdClass::class, $value);

        return $value;
    }

    /**
     * The audit events whose actor is the user of the test, in the order they were written.
     *
     * @phpstan-impure
     *
     * @return list<array{row: array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}, event: stdClass, payload: string}>
     */
    private function audit(): array
    {
        $events = [];
        foreach (TenancyRows::eventsOf(self::principalIdOf($this->subject), 'audit.events.v1') as $row) {
            self::assertSame(AuditEmitter::TYPE, $row['type']);
            $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            $events[] = ['row' => $row, 'event' => $event, 'payload' => $row['payload']];
        }

        return $events;
    }

    private function tenant(): string
    {
        $organizationId = $this->id(self::call($this->client, 'POST', '/v1/organizations', $this->token, ['name' => 'Riverside Allotments']));

        return $this->id(self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => 'North plots']));
    }

    private function rename(string $tenantId, string $name): void
    {
        $this->client->request('PATCH', '/v1/tenants/' . $tenantId, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => self::MERGE_PATCH,
        ], content: json_encode(['name' => $name], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<array-key, mixed> $answer
     */
    private function id(array $answer): string
    {
        self::assertIsString($answer['id'] ?? null);

        return $answer['id'];
    }
}
