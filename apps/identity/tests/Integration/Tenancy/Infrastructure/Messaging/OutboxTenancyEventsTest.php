<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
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
    private const array OF_A_NEW_TENANT = [
        OutboxTenancyEvents::ORGANIZATION_CREATED,
        OutboxTenancyEvents::TENANT_CREATED,
        OutboxTenancyEvents::MEMBERSHIP_CREATED,
        OutboxTenancyEvents::ROLE_CREATED,
        OutboxTenancyEvents::ROLE_CREATED,
    ];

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

    public function testTheActivationOfATenantWritesTheTenantThenTheOwnerMembershipOfItsFounderAndItsDefaultRolesInThatTenant(): void
    {
        $organizationId = $this->organization();

        [$tenant, $traceparent] = $this->traced('POST', sprintf('/v1/organizations/%s/tenants', $organizationId), ['name' => 'North plots']);

        $tenantId = $this->id($tenant);
        self::assertCount(1, $this->events(), 'No event names a tenant that is not active.');
        Provisioning::complete(self::getContainer(), Ulid::fromString($tenantId));
        $events = array_slice($this->events(), 1);
        self::assertCount(4, $events);
        $created = $this->assertEvent($events[0], OutboxTenancyEvents::TENANT_CREATED, $tenantId, $tenantId, $traceparent, byService: true);
        self::assertEquals((object) ['organizationId' => $organizationId, 'status' => 'active'], $created->data);
        $membership = $this->assertEvent($events[1], OutboxTenancyEvents::MEMBERSHIP_CREATED, $tenantId, Ulid::fromString($events[1]['aggregateid'])->toBase32(), $traceparent, byService: true);
        self::assertEquals((object) ['userId' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner'], $membership->data);
        self::assertSame([['user_id' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf(Ulid::fromString($tenantId)->toRfc4122()));
        foreach ([RolePermission::values(), ['can_view_audit_log']] as $index => $permissions) {
            $role = $events[2 + $index];
            self::assertEquals((object) ['permissions' => $permissions], $this->assertEvent($role, OutboxTenancyEvents::ROLE_CREATED, $tenantId, Ulid::fromString($role['aggregateid'])->toBase32(), $traceparent, byService: true)->data);
        }
    }

    public function testAGroupWritesItsCreationItsChangesItsMembersAndItsDeletionWithoutItsNameAndDescription(): void
    {
        $tenant = $this->id(self::createTenant($this->client, $this->token, $this->organization()));
        $groups = sprintf('/v1/tenants/%s/groups', $tenant);
        $user = self::principalIdOf($this->subject)->toRfc4122();

        [$group, $created] = $this->traced('POST', $groups, ['name' => 'Pruners', 'description' => 'In winter.']);
        $id = $this->id($group);
        foreach (['"1"' => 'Orchard', '"2"' => 'Orchard'] as $etag => $name) {
            self::patch($this->client, $groups . '/' . $id, $this->token, ['name' => $name], $etag);
            self::assertResponseStatusCodeSame(200);
        }
        foreach (['PUT', 'PUT', 'DELETE', 'PUT'] as $method) {
            self::call($this->client, $method, sprintf('%s/%s/members/%s', $groups, $id, $user), $this->token);
            self::assertResponseStatusCodeSame(204);
        }
        [, $deleted] = $this->traced('DELETE', $groups . '/' . $id . '?confirm=true');

        $events = array_slice($this->events(), 5);
        $member = (object) ['userId' => $user];
        $expected = [
            [OutboxTenancyEvents::GROUP_CREATED, new stdClass()],
            [OutboxTenancyEvents::GROUP_CHANGED, new stdClass()],
            [OutboxTenancyEvents::GROUP_MEMBER_ADDED, $member],
            [OutboxTenancyEvents::GROUP_MEMBER_REMOVED, $member],
            [OutboxTenancyEvents::GROUP_MEMBER_ADDED, $member],
            [OutboxTenancyEvents::GROUP_DELETED, new stdClass()],
        ];
        self::assertCount(count($expected), $events, 'What changed nothing wrote nothing.');
        self::assertSame([$created, $deleted], [$events[0]['traceparent'], $events[5]['traceparent']]);
        foreach ($expected as $index => [$type, $data]) {
            self::assertEquals($data, $this->assertEvent($events[$index], $type, $tenant, $id, $events[$index]['traceparent'], $index + 1)->data);
            self::assertStringNotContainsString('Pruners', $events[$index]['payload']);
            self::assertStringNotContainsString('winter', $events[$index]['payload']);
        }
    }

    public function testAnAssignmentOfARoleWritesItsCreationAndItsDeletionUnlessTheRoleGoesWithIt(): void
    {
        $tenant = $this->id(self::createTenant($this->client, $this->token, $this->organization()));
        [$roles, $groups] = [sprintf('/v1/tenants/%s/roles', $tenant), sprintf('/v1/tenants/%s/groups', $tenant)];
        $user = self::principalIdOf($this->subject)->toRfc4122();
        $role = $this->id(self::call($this->client, 'POST', $roles, $this->token, ['name' => 'Volunteers']));
        $group = $this->id(self::call($this->client, 'POST', $groups, $this->token, ['name' => 'Pruners']));
        $member = sprintf('%s/%s/members/%s', $roles, $role, $user);

        [, $created] = $this->traced('PUT', $member);
        self::call($this->client, 'PUT', $member, $this->token);
        [, $deleted] = $this->traced('DELETE', $member);
        self::call($this->client, 'PUT', sprintf('%s/%s/groups/%s', $roles, $role, $group), $this->token);
        self::call($this->client, 'DELETE', $groups . '/' . $group . '?confirm=true', $this->token);
        self::call($this->client, 'PUT', $member, $this->token);
        self::call($this->client, 'DELETE', $roles . '/' . $role . '?confirm=true', $this->token);
        self::assertResponseStatusCodeSame(204);

        $events = array_slice($this->events(), 7);
        [$toMember, $toGroup] = [(object) ['roleId' => $role, 'userId' => $user], (object) ['roleId' => $role, 'groupId' => $group]];
        $expected = [
            [OutboxTenancyEvents::ROLE_ASSIGNMENT_CREATED, $toMember, 1],
            [OutboxTenancyEvents::ROLE_ASSIGNMENT_DELETED, $toMember, 2],
            [OutboxTenancyEvents::ROLE_ASSIGNMENT_CREATED, $toGroup, 1],
            [OutboxTenancyEvents::ROLE_ASSIGNMENT_DELETED, $toGroup, 2],
            [OutboxTenancyEvents::GROUP_DELETED, new stdClass(), 2],
            [OutboxTenancyEvents::ROLE_ASSIGNMENT_CREATED, $toMember, 1],
            [OutboxTenancyEvents::ROLE_DELETED, (object) ['permissions' => []], 2],
        ];
        self::assertSame(array_column($expected, 0), array_column($events, 'type'));
        self::assertSame([$created, $deleted], array_slice(array_column($events, 'traceparent'), 0, 2));
        $aggregates = array_column($events, 'aggregateid');
        self::assertCount(5, array_unique($aggregates), 'The deletion of an assignment is of the one that was created.');
        self::assertSame(array_slice($aggregates, 0, 1), array_slice($aggregates, 1, 1));
        foreach ($events as $index => $event) {
            self::assertArrayHasKey($index, $expected);
            [$type, $data, $version] = $expected[$index];
            self::assertEquals($data, $this->assertEvent($event, $type, $tenant, Ulid::fromString($event['aggregateid'])->toBase32(), $event['traceparent'], $version)->data);
        }
    }

    public function testARoleWritesItsCreationItsChangesAndItsDeletionWithItsPermissionsAndWithoutItsName(): void
    {
        $tenant = $this->id(self::createTenant($this->client, $this->token, $this->organization()));
        $roles = sprintf('/v1/tenants/%s/roles', $tenant);

        [$role, $created] = $this->traced('POST', $roles, ['name' => 'Volunteers', 'permissions' => ['can_view_audit_log', 'can_manage_members']]);
        $id = $this->id($role);
        self::patch($this->client, $roles . '/' . $id, $this->token, ['permissions' => ['can_manage_groups', 'can_view_audit_log']]);
        self::assertResponseStatusCodeSame(200);
        self::patch($this->client, $roles . '/' . $id, $this->token, ['name' => 'Helpers'], '"2"');
        self::assertResponseStatusCodeSame(200);
        self::patch($this->client, $roles . '/' . $id, $this->token, ['name' => 'Helpers', 'permissions' => ['can_view_audit_log', 'can_manage_groups']], '"3"');
        self::assertResponseStatusCodeSame(200);
        [, $deleted] = $this->traced('DELETE', $roles . '/' . $id);

        $events = array_slice($this->events(), 5);
        self::assertSame(
            [[OutboxTenancyEvents::ROLE_CREATED, 1], [OutboxTenancyEvents::ROLE_CHANGED, 2], [OutboxTenancyEvents::ROLE_CHANGED, 3], [OutboxTenancyEvents::ROLE_DELETED, 4]],
            array_map(static fn(array $event): array => [$event['type'], $event['aggregate_version']], $events),
            'The change to what the role was already wrote nothing.',
        );
        self::assertCount(4, $events);
        self::assertEquals((object) ['permissions' => ['can_manage_members', 'can_view_audit_log']], $this->assertEvent($events[0], OutboxTenancyEvents::ROLE_CREATED, $tenant, $id, $created)->data);
        self::assertEquals((object) ['permissions' => ['can_manage_groups', 'can_view_audit_log']], $this->assertEvent($events[1], OutboxTenancyEvents::ROLE_CHANGED, $tenant, $id, $events[1]['traceparent'], 2)->data);
        self::assertEquals((object) ['permissions' => ['can_manage_groups', 'can_view_audit_log']], $this->assertEvent($events[3], OutboxTenancyEvents::ROLE_DELETED, $tenant, $id, $deleted, 4)->data);
        foreach ($events as $event) {
            self::assertStringNotContainsString('Volunteers', $event['payload']);
            self::assertStringNotContainsString('Helpers', $event['payload']);
        }
    }

    public function testTheFirstSignUpWritesThePersonalOrganizationItsTenantTheOwnerMembershipAndTheDefaultRolesAndARepeatedOneNothing(): void
    {
        [$organization, $traceparent] = $this->traced('POST', '/v1/me/sign-up');
        self::assertCount(1, $this->events(), 'No event names a tenant that is not active.');
        self::signUp($this->client, $this->token);
        self::signUp($this->client, $this->token);

        $events = $this->events();
        self::assertCount(5, $events);
        self::assertSame(self::OF_A_NEW_TENANT, array_column($events, 'type'));
        $personal = $this->assertEvent($events[0], OutboxTenancyEvents::ORGANIZATION_CREATED, null, $this->id($organization), $traceparent);
        self::assertEquals((object) ['personal' => true], $personal->data);
        $tenantId = Ulid::fromString($events[1]['aggregateid'])->toBase32();
        $this->assertEvent($events[1], OutboxTenancyEvents::TENANT_CREATED, $tenantId, $tenantId, $traceparent, byService: true);
        $this->assertEvent($events[2], OutboxTenancyEvents::MEMBERSHIP_CREATED, $tenantId, Ulid::fromString($events[2]['aggregateid'])->toBase32(), $traceparent, byService: true);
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

    public function testRemovingAMemberWritesTheRevocationOfTheMembershipAfterThatOfItsGroup(): void
    {
        $tenant = $this->id(self::createTenant($this->client, $this->token, $this->organization()));
        $member = self::principalIdOf(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), Ulid::fromString($tenant), $member);
        $group = $this->id(self::call($this->client, 'POST', sprintf('/v1/tenants/%s/groups', $tenant), $this->token, ['name' => 'Pruners']));
        self::call($this->client, 'PUT', sprintf('/v1/tenants/%s/groups/%s/members/%s', $tenant, $group, $member->toRfc4122()), $this->token);
        self::assertResponseStatusCodeSame(204);
        $before = count($this->events());

        [, $traceparent] = $this->traced('DELETE', sprintf('/v1/tenants/%s/members/%s', $tenant, $member->toRfc4122()));

        $events = array_slice($this->events(), $before);
        self::assertSame([OutboxTenancyEvents::GROUP_MEMBER_REMOVED, OutboxTenancyEvents::MEMBERSHIP_REVOKED], array_column($events, 'type'));
        self::assertCount(2, $events);
        $membership = Ulid::fromString($events[1]['aggregateid'])->toBase32();
        self::assertEquals((object) ['userId' => $member->toRfc4122(), 'role' => 'member', 'reason' => 'removed'], $this->assertEvent($events[1], OutboxTenancyEvents::MEMBERSHIP_REVOKED, $tenant, $membership, $traceparent, 2)->data);
    }

    public function testEachChangeOfTheRoleOfAMembershipAndItsRemovalWriteTheNextVersionOfIt(): void
    {
        $tenant = $this->id(self::createTenant($this->client, $this->token, $this->organization()));
        [$member, $other] = [self::principalIdOf(Uuid::v4()->toRfc4122()), self::principalIdOf(Uuid::v4()->toRfc4122())];
        foreach ([$member, $other] as $user) {
            StoredTenants::addMember(self::getContainer(), Ulid::fromString($tenant), $user);
        }
        $owner = sprintf('/v1/tenants/%s/owners/%s', $tenant, $member->toRfc4122());
        $transfer = sprintf('/v1/tenants/%s/transfer-ownership', $tenant);
        $written = function (string $method, string $uri, ?array $json = null) use ($tenant): array {
            $before = count($this->events());
            [, $traceparent] = $this->traced($method, $uri, $json);

            return array_map(function (array $row) use ($tenant, $traceparent): array {
                $data = $this->assertEvent($row, $row['type'], $tenant, Ulid::fromString($row['aggregateid'])->toBase32(), $traceparent, $row['aggregate_version'])->data ?? null;

                return [$row['type'], $row['aggregate_version'], (array) $data];
            }, array_slice($this->events(), $before));
        };
        $of = static fn(Uuid $user, string $role): array => ['userId' => $user->toRfc4122(), 'role' => $role];

        self::assertSame([[OutboxTenancyEvents::MEMBERSHIP_CHANGED, 2, $of($member, 'owner')]], $written('PUT', $owner));
        self::assertSame([], $written('PUT', $owner), 'A repeated promotion.');
        self::assertSame(
            [[OutboxTenancyEvents::MEMBERSHIP_CHANGED, 2, $of($other, 'owner')], [OutboxTenancyEvents::MEMBERSHIP_CHANGED, 3, $of($member, 'member')]],
            $written('POST', $transfer, ['fromUserId' => $member->toRfc4122(), 'toUserId' => $other->toRfc4122()]),
        );
        self::assertSame([[OutboxTenancyEvents::MEMBERSHIP_REVOKED, 4, [...$of($member, 'member'), 'reason' => 'removed']]], $written('DELETE', sprintf('/v1/tenants/%s/members/%s', $tenant, $member->toRfc4122())));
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
        $tenant = self::createTenant($this->client, $this->token, $this->id($first), headers: ['Idempotency-Key' => $key]);
        self::assertSame($tenant, self::call($this->client, 'POST', $tenants, $this->token, ['name' => 'North plots'], ['Idempotency-Key' => $key]));
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');

        self::assertSame(self::OF_A_NEW_TENANT, array_column($this->events(), 'type'));
    }

    public function testNoEventCarriesTheEmailOrTheNamesTheSignUpTookFromIt(): void
    {
        self::signUp($this->client, $this->token);
        $organization = TenancyRows::personalOrganizationsOf(self::principalIdOf($this->subject));
        self::assertSame(self::EMAIL, $organization[0]['name'] ?? null);
        self::assertSame(self::EMAIL, TenancyRows::tenantsOf($organization[0]['id'])[0]['name'] ?? null);

        $events = TenancyRows::eventsOf(self::principalIdOf($this->subject));
        self::assertSame([...self::OF_A_NEW_TENANT, ...array_fill(0, 6, AccessAuditEmitter::PERMISSION_CHANGED), ...array_fill(0, 5, AuditEmitter::TYPE)], self::byTopicAndType($events));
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

    /**
     * @param list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}> $events
     *
     * @return list<string> the types of the events, the facts of identity in order first, then the audited permissions and changes
     */
    private static function byTopicAndType(array $events): array
    {
        $of = static fn(string $prefix): array => array_values(array_filter(array_column($events, 'type'), static fn(string $type): bool => str_starts_with($type, $prefix)));

        return [...$of('identity.'), ...$of(AccessAuditEmitter::PERMISSION_CHANGED), ...$of(AuditEmitter::TYPE)];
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
     * @phpstan-impure
     *
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    private function events(): array
    {
        return TenancyRows::eventsOf(self::principalIdOf($this->subject), 'identity.events.v1');
    }

    /**
     * @param array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string} $row
     */
    private function assertEvent(array $row, string $type, ?string $tenantId, string $aggregateId, string $traceparent, int $version = 1, bool $byService = false): stdClass
    {
        // The outbox keeps the JSON text the emitter encoded, which the relay publishes unchanged.
        self::assertStringStartsWith('{"specversion":"1.0","type":"' . $type . '","source":"urn:gm:identity",', $row['payload']);
        $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 7) . '/contracts/events', $type)->assertProduced($event);
        self::assertSame([$type, 'identity.events.v1', explode('.', $type)[1] ?? '', $version], [$row['type'], $row['topic'], $row['aggregatetype'], $row['aggregate_version']]);
        // A step of a workflow writes in a span of its own of the trace.
        $length = $byService ? 36 : 55;
        self::assertSame(substr($traceparent, 0, $length), substr($row['traceparent'], 0, $length));
        self::assertSame(null === $tenantId ? null : Ulid::fromString($tenantId)->toRfc4122(), $row['tenant_id']);
        if (null === $tenantId) {
            self::assertObjectNotHasProperty('tenant', $event);
        } else {
            self::assertSame($tenantId, $event->tenant ?? null);
        }
        self::assertSame(Ulid::fromString($aggregateId)->toRfc4122(), $row['aggregateid']);
        self::assertSame($row['aggregateid'], $event->subject ?? null);
        self::assertSame($version, $event->aggregateversion ?? null);
        $user = 'user:' . self::principalIdOf($this->subject)->toRfc4122();
        self::assertSame($byService ? ['service:identity', $user] : [$user, null], [$event->actor ?? null, $event->onbehalfof ?? null]);
        self::assertSame($row['traceparent'], $event->traceparent ?? null);

        return $event;
    }
}
