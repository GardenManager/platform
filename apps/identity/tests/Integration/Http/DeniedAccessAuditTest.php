<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\ManageMembersProbeCommand;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\Access\DenialLimit;
use GardenManager\Platform\Audit\Access\DeniedAccessRecorder;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The denied requests of identity in its outbox, against the OpenFGA of the test run: each one a single
 * audit.access.denied.v1 of the tenant of its URL, or audit.cell-access.denied.v1 outside every tenant, with the permission, the object, the route and the trace of the
 * request, up to the limit of a principal in a tenant per minute.
 */
#[CoversClass(DeniedAccessRecorder::class)]
final class DeniedAccessAuditTest extends WebTestCase
{
    use ApiRequests;
    use ClockSensitiveTrait;
    use RecordsSpans;

    private const string TRACE = '0af7651916cd43dd8448eb211c80319c';
    private const string CALLER = 'b7ad6b7169203331';

    private KernelBrowser $client;
    private Ulid $tenant;
    private string $member;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        $this->member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        AuthorizationTuples::member(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($this->member));
    }

    public function testARequestTheVoterDeniesIsRecordedOnceWithThePermissionAndTheTraceOfTheRequest(): void
    {
        $traceparent = $this->denied('GET', sprintf('/v1/tenants/%s/authorization-probe/voter', $this->tenant), $this->member);

        $events = $this->deniedOf($this->member);
        self::assertCount(1, $events);
        $event = $this->assertDenial($events[0], $this->member, $traceparent);
        self::assertEquals((object) [
            'permission' => 'can_manage_members',
            'object' => 'tenant:' . $this->tenant,
            'deniedBy' => 'voter',
            'route' => 'test_authorization_probe_voter',
        ], $event->data);
    }

    public function testADeniedPermissionOfACommandIsRecordedWithTheClassOfTheCommand(): void
    {
        $traceparent = $this->denied('POST', sprintf('/v1/tenants/%s/authorization-probe/members', $this->tenant), $this->member);

        $events = $this->deniedOf($this->member);
        self::assertCount(1, $events);
        self::assertEquals((object) [
            'permission' => 'can_manage_members',
            'object' => 'tenant:' . $this->tenant,
            'deniedBy' => 'permission',
            'route' => 'test_authorization_probe_members',
            'messageClass' => ManageMembersProbeCommand::class,
        ], $this->assertDenial($events[0], $this->member, $traceparent)->data);
    }

    public function testARefusalOfTheMembershipGateIsRecordedInTheTenantOfTheUrl(): void
    {
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());

        $traceparent = $this->denied('GET', sprintf('/v1/tenants/%s/tenancy-probe', $this->tenant), $stranger, 'tenant-access-revoked');

        $events = $this->deniedOf($stranger);
        self::assertCount(1, $events);
        self::assertEquals((object) [
            'permission' => 'can_view_tenant',
            'object' => 'tenant:' . $this->tenant,
            'deniedBy' => 'membership-gate',
            'route' => 'test_tenancy_probe',
        ], $this->assertDenial($events[0], $stranger, $traceparent)->data);
    }

    public function testADenialOutsideEveryTenantIsRecordedInTheAuditLogOfTheCell(): void
    {
        $owner = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($this->client, $owner);
        $organization = self::createOrganization($this->client, $owner);
        self::assertIsString($organization['id'] ?? null);
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'kai@example.com', 'email_verified' => true]);
        self::startSession($this->client, $stranger);

        $traceparent = $this->denied('POST', sprintf('/v1/organizations/%s/tenants', $organization['id']), $stranger, json: ['name' => 'North plots']);

        self::assertSame([], $this->deniedOf($stranger));
        $events = $this->deniedOf($stranger, AccessAuditEmitter::CELL_ACCESS_DENIED);
        self::assertCount(1, $events);
        self::assertNull($events[0]['tenant_id']);
        $event = json_decode($events[0]['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AccessAuditEmitter::CELL_ACCESS_DENIED)->assertProduced($event);
        self::assertSame(['user:' . AuthorizationTuples::principalOf($stranger)->toRfc4122(), $traceparent], [$event->actor ?? null, $event->traceparent ?? null]);
        self::assertEquals((object) [
            'permission' => 'can_create_tenant',
            'object' => 'organization:' . $organization['id'],
            'deniedBy' => 'permission',
            'route' => '_api_/organizations/{organizationId}/tenants_post',
            'messageClass' => CreateTenantCommand::class,
        ], $event->data ?? null);
    }

    public function testRepeatedDenialsOfAPrincipalInATenantAreAnsweredAlikeAndRecordedUpToTheLimitOfAMinute(): void
    {
        self::mockTime();
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());

        for ($request = 0; $request < DenialLimit::TENANT_LIMIT + 2; ++$request) {
            $this->denied('GET', sprintf('/v1/tenants/%s/tenancy-probe', $this->tenant), $stranger, 'tenant-access-revoked');
        }

        self::assertCount(DenialLimit::TENANT_LIMIT, $this->deniedOf($stranger));
        self::assertContains(
            sprintf('user:%s was denied more than %d requests of the tenant in a minute; the audit log records no more of them in this minute.', AuthorizationTuples::principalOf($stranger)->toRfc4122(), DenialLimit::TENANT_LIMIT),
            CapturedLog::messages('warning'),
        );
        self::assertSame([], CapturedLog::messages('error'));
    }

    /**
     * Sends a request that continues the trace of a caller, requires its 403 problem and answers the traceparent of its
     * server span.
     *
     * @param array<string, mixed>|null $json
     */
    private function denied(string $method, string $uri, string $token, ?string $problemType = null, ?array $json = null): string
    {
        $this->recordedSpans()->clear();
        $problem = self::call($this->client, $method, $uri, $token, $json, ['traceparent' => sprintf('00-%s-%s-01', self::TRACE, self::CALLER)]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        if (null !== $problemType) {
            self::assertSame($problemType, $problem['type'] ?? null);
        }
        $servers = array_values(array_filter($this->recordedSpans()->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        self::assertCount(1, $servers);

        return sprintf('00-%s-%s-01', self::TRACE, $servers[0]->getSpanId());
    }

    /**
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    private function deniedOf(string $token, string $type = AccessAuditEmitter::ACCESS_DENIED): array
    {
        return array_values(array_filter(
            TenancyRows::eventsOf(AuthorizationTuples::principalOf($token), 'audit.events.v1'),
            static fn(array $row): bool => $type === $row['type'],
        ));
    }

    /**
     * @param array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string} $row
     */
    private function assertDenial(array $row, string $token, string $traceparent): stdClass
    {
        $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AccessAuditEmitter::ACCESS_DENIED)->assertProduced($event);
        self::assertSame($this->tenant->toRfc4122(), $row['tenant_id']);
        self::assertSame($this->tenant->toBase32(), $event->tenant ?? null);
        self::assertSame('user:' . AuthorizationTuples::principalOf($token)->toRfc4122(), $event->actor ?? null);
        self::assertSame($traceparent, $event->traceparent ?? null);
        self::assertSame($traceparent, $row['traceparent']);
        self::assertInstanceOf(stdClass::class, $event->data ?? null);

        return $event;
    }
}
