<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\AccessAuditEmitter;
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
 * The grants and revocations of memberships in the outbox of identity_test, as the requests of the API write them: one
 * audit.permission.changed.v1 of the tenant each, with the actor, the subject, the relation and the trace of the
 * request, and none of a command that rolled back.
 */
#[CoversClass(OutboxPermissionAudit::class)]
#[CoversClass(MembershipRemoval::class)]
final class OutboxPermissionAuditTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private const string TRACE = '0af7651916cd43dd8448eb211c80319c';
    private const string CALLER = 'b7ad6b7169203331';

    private KernelBrowser $client;
    private string $subject;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->subject = Uuid::v4()->toRfc4122();
        $this->token = StubOidcProvider::accessToken($this->subject, ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->token);
    }

    protected function tearDown(): void
    {
        FailAfterTenantInsert::$armed = false;
        self::selfSignUp(true);
        parent::tearDown();
    }

    public function testCreatingATenantRecordsTheGrantOfItsOwnerInTheTenant(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);

        [$tenant, $traceparent] = $this->traced('POST', sprintf('/v1/organizations/%s/tenants', $organization['id']), ['name' => 'North plots']);

        self::assertIsString($tenant['id'] ?? null);
        $changes = $this->changesOf($this->subject);
        self::assertCount(1, $changes);
        self::assertEquals((object) [
            'change' => 'grant',
            'subject' => 'user:' . self::principalIdOf($this->subject)->toRfc4122(),
            'relation' => 'owner',
            'object' => 'tenant:' . $tenant['id'],
        ], $this->assertChange($changes[0], Ulid::fromString($tenant['id']), $this->subject, $traceparent)->data);
    }

    public function testASignUpRecordsTheGrantOfTheOwnerOfItsTenantAndNotTheAdminOfItsOrganization(): void
    {
        [, $traceparent] = $this->traced('POST', '/v1/me/sign-up');

        $changes = $this->changesOf($this->subject);
        self::assertCount(1, $changes);
        self::assertIsString($changes[0]['tenant_id']);
        $tenant = Ulid::fromString($changes[0]['tenant_id']);
        self::assertEquals((object) [
            'change' => 'grant',
            'subject' => 'user:' . self::principalIdOf($this->subject)->toRfc4122(),
            'relation' => 'owner',
            'object' => 'tenant:' . $tenant,
        ], $this->assertChange($changes[0], $tenant, $this->subject, $traceparent)->data);
    }

    public function testRemovingAMembershipRecordsItsRevocationWithItsActorSubjectAndTenant(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $leaving = StubOidcProvider::accessToken($subject);
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        StoredTenants::addOwner(self::getContainer(), $tenant, self::principalIdOf($subject));

        $this->recordedSpans()->clear();
        self::call($this->client, 'POST', sprintf('/v1/tenants/%s/tenancy-probe/leave', $tenant), $leaving, headers: ['traceparent' => sprintf('00-%s-%s-01', self::TRACE, self::CALLER)]);

        self::assertResponseStatusCodeSame(204);
        $changes = $this->changesOf($subject);
        self::assertCount(1, $changes);
        self::assertEquals((object) [
            'change' => 'revoke',
            'subject' => 'user:' . self::principalIdOf($subject)->toRfc4122(),
            'relation' => 'owner',
            'object' => 'tenant:' . $tenant,
        ], $this->assertChange($changes[0], $tenant, $subject, $this->serverTraceparent())->data);
    }

    public function testACommandThatRollsBackRecordsNoPermissionChange(): void
    {
        $lastSubject = Uuid::v4()->toRfc4122();
        $lastOwner = StubOidcProvider::accessToken($lastSubject);
        $tenant = StoredTenants::create(self::getContainer(), owner: self::principalIdOf($lastSubject));
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);

        FailAfterTenantInsert::$armed = true;
        self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organization['id']), $this->token, ['name' => 'North plots']);
        self::assertResponseStatusCodeSame(500);
        FailAfterTenantInsert::$armed = false;
        $problem = self::call($this->client, 'POST', sprintf('/v1/tenants/%s/tenancy-probe/leave', $tenant), $lastOwner);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('tenant-last-owner', $problem['type'] ?? null);
        self::assertSame([], $this->changesOf($this->subject), 'The grant of the owner of the tenant whose creation failed rolled back with it.');
        self::assertSame([], $this->changesOf($lastSubject), 'The last owner keeps the tenant.');
    }

    public function testGrantingAndRevokingAnAdminOfAnOrganizationRecordNothingUntilALogOfTheCellExists(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $other = Uuid::v4()->toRfc4122();
        self::startSession($this->client, StubOidcProvider::accessToken($other));
        $admin = sprintf('/v1/organizations/%s/admins/%s', $organization['id'], self::principalIdOf($other)->toRfc4122());

        self::call($this->client, 'PUT', $admin, $this->token);
        self::assertResponseStatusCodeSame(204);
        self::call($this->client, 'DELETE', $admin, $this->token);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->changesOf($this->subject));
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

        return [$answer, $this->serverTraceparent()];
    }

    private function serverTraceparent(): string
    {
        $servers = array_values(array_filter($this->recordedSpans()->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        self::assertCount(1, $servers);

        return sprintf('00-%s-%s-01', self::TRACE, $servers[0]->getSpanId());
    }

    /**
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    private function changesOf(string $subject): array
    {
        return array_values(array_filter(
            TenancyRows::eventsOf(self::principalIdOf($subject), 'audit.events.v1'),
            static fn(array $row): bool => AccessAuditEmitter::PERMISSION_CHANGED === $row['type'],
        ));
    }

    /**
     * @param array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string} $row
     */
    private function assertChange(array $row, Ulid $tenant, string $actor, string $traceparent): stdClass
    {
        $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 7) . '/contracts/events', AccessAuditEmitter::PERMISSION_CHANGED)->assertProduced($event);
        self::assertSame($tenant->toRfc4122(), $row['tenant_id']);
        self::assertSame($tenant->toBase32(), $event->tenant ?? null);
        self::assertSame('user:' . self::principalIdOf($actor)->toRfc4122(), $event->actor ?? null);
        self::assertSame($traceparent, $event->traceparent ?? null);
        self::assertInstanceOf(stdClass::class, $event->data ?? null);

        return $event;
    }
}
