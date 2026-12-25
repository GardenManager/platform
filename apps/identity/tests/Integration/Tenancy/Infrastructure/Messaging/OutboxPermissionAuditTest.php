<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxPermissionAudit;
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
 * The grants and revocations of memberships and of the permissions of roles in the outbox of identity_test, as the
 * requests of the API write them: one audit.permission.changed.v1 of the tenant each, with the actor, the subject, the
 * relation and the trace of the request, and none of a command that rolled back.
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

    public function testCreatingATenantRecordsTheGrantOfItsOwnerAndOfThePermissionsOfItsDefaultRolesInTheTenant(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);

        [$tenant, $traceparent] = $this->traced('POST', sprintf('/v1/organizations/%s/tenants', $organization['id']), ['name' => 'North plots']);

        self::assertIsString($tenant['id'] ?? null);
        self::assertSame([], $this->changesOf($this->subject), 'The request grants nothing.');
        Provisioning::complete(self::getContainer(), Ulid::fromString($tenant['id']));
        $changes = $this->changesOf($this->subject);
        self::assertCount(6, $changes);
        self::assertEquals((object) [
            'change' => 'grant',
            'subject' => 'user:' . self::principalIdOf($this->subject)->toRfc4122(),
            'relation' => 'owner',
            'object' => 'tenant:' . $tenant['id'],
        ], $this->assertChange($changes[0], Ulid::fromString($tenant['id']), $this->subject, $traceparent, byService: true)->data);
        $roles = TenancyRows::defaultRolesOf(Ulid::fromString($tenant['id']));
        $expected = [];
        foreach ([[$roles['administrator'], RolePermission::values()], [$roles['auditor'], ['can_view_audit_log']]] as [$role, $permissions]) {
            foreach ($permissions as $permission) {
                $expected[] = (object) [
                    'change' => 'grant',
                    'subject' => sprintf('role:%s/%s#assignee', $tenant['id'], $role),
                    'relation' => $permission,
                    'object' => 'tenant:' . $tenant['id'],
                ];
            }
        }
        self::assertEquals($expected, array_map(fn(array $change): mixed => $this->assertChange($change, Ulid::fromString($tenant['id']), $this->subject, $traceparent, byService: true)->data, array_slice($changes, 1)));
    }

    public function testAChangeAndTheDeletionOfARoleRecordEachPermissionItGainedOrLost(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);
        $roles = sprintf('/v1/tenants/%s/roles', $tenant['id']);
        $role = self::call($this->client, 'POST', $roles, $this->token, ['name' => 'Volunteers', 'permissions' => ['can_manage_members', 'can_manage_groups']]);
        self::assertIsString($role['id'] ?? null);

        self::patch($this->client, $roles . '/' . $role['id'], $this->token, ['permissions' => ['can_manage_groups', 'can_view_audit_log']]);
        self::assertResponseStatusCodeSame(200);
        self::patch($this->client, $roles . '/' . $role['id'], $this->token, ['name' => 'Helpers'], '"2"');
        self::assertResponseStatusCodeSame(200);
        self::call($this->client, 'DELETE', $roles . '/' . $role['id'], $this->token);
        self::assertResponseStatusCodeSame(204);

        $subject = sprintf('role:%s/%s#assignee', $tenant['id'], $role['id']);
        $data = array_map(fn(array $change): mixed => $this->assertChange($change, Ulid::fromString($tenant['id']), $this->subject, $change['traceparent'])->data, array_slice($this->changesOf($this->subject), 6));
        self::assertEquals(array_map(static fn(array $change): stdClass => (object) ['change' => $change[0], 'subject' => $subject, 'relation' => $change[1], 'object' => 'tenant:' . $tenant['id']], [
            ['grant', 'can_manage_members'],
            ['grant', 'can_manage_groups'],
            ['revoke', 'can_manage_members'],
            ['grant', 'can_view_audit_log'],
            ['revoke', 'can_manage_groups'],
            ['revoke', 'can_view_audit_log'],
        ]), $data);
    }

    public function testEachMemberOfAGroupIsAGrantOfTheGroupAndARevocationWhenTheyLeaveOrTheGroupIsDeleted(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);
        $groups = sprintf('/v1/tenants/%s/groups', $tenant['id']);
        $group = self::call($this->client, 'POST', $groups, $this->token, ['name' => 'Pruners']);
        self::assertIsString($group['id'] ?? null);
        $jo = self::principalIdOf($this->subject);
        $sam = self::principalIdOf(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), Ulid::fromString($tenant['id']), $sam);
        $change = function (string $method, string $path) use ($groups, $group): void {
            self::call($this->client, $method, $groups . '/' . $group['id'] . $path, $this->token);
            self::assertResponseStatusCodeSame(204);
        };

        $change('PUT', '/members/' . $sam->toRfc4122());
        $change('PUT', '/members/' . $jo->toRfc4122());
        $change('PUT', '/members/' . $jo->toRfc4122());
        $change('DELETE', '/members/' . $sam->toRfc4122());
        $change('PUT', '/members/' . $sam->toRfc4122());
        $change('DELETE', '?confirm=true');

        $data = array_map(fn(array $change): mixed => $this->assertChange($change, Ulid::fromString($tenant['id']), $this->subject, $change['traceparent'])->data, array_slice($this->changesOf($this->subject), 6));
        self::assertEquals(array_map(static fn(array $change): stdClass => (object) [
            'change' => $change[0],
            'subject' => 'user:' . $change[1]->toRfc4122(),
            'relation' => 'member',
            'object' => sprintf('group:%s/%s', $tenant['id'], $group['id']),
        ], [['grant', $sam], ['grant', $jo], ['revoke', $sam], ['grant', $sam], ['revoke', $jo], ['revoke', $sam]]), $data);
    }

    public function testEachAssignmentOfARoleIsAGrantOfTheRoleAndARevocationWhenItGoesOrItsGroupOrTheRoleDoes(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);
        $uri = sprintf('/v1/tenants/%s', $tenant['id']);
        $role = self::call($this->client, 'POST', $uri . '/roles', $this->token, ['name' => 'Volunteers']);
        $group = self::call($this->client, 'POST', $uri . '/groups', $this->token, ['name' => 'Pruners']);
        self::assertIsString($role['id'] ?? null);
        self::assertIsString($group['id'] ?? null);
        $jo = self::principalIdOf($this->subject)->toRfc4122();
        $toMember = sprintf('%s/roles/%s/members/%s', $uri, $role['id'], $jo);

        foreach ([['PUT', $toMember], ['PUT', $toMember], ['DELETE', $toMember], ['PUT', sprintf('%s/roles/%s/groups/%s', $uri, $role['id'], $group['id'])], ['DELETE', $uri . '/groups/' . $group['id'] . '?confirm=true'], ['PUT', $toMember], ['DELETE', $uri . '/roles/' . $role['id'] . '?confirm=true']] as [$method, $path]) {
            self::call($this->client, $method, $path, $this->token);
            self::assertResponseStatusCodeSame(204);
        }

        $data = array_map(fn(array $change): mixed => $this->assertChange($change, Ulid::fromString($tenant['id']), $this->subject, $change['traceparent'])->data, array_slice($this->changesOf($this->subject), 6));
        [$user, $members] = ['user:' . $jo, sprintf('group:%s/%s#member', $tenant['id'], $group['id'])];
        self::assertEquals(array_map(static fn(array $change): stdClass => (object) [
            'change' => $change[0],
            'subject' => $change[1],
            'relation' => 'assignee',
            'object' => sprintf('role:%s/%s', $tenant['id'], $role['id']),
        ], [['grant', $user], ['revoke', $user], ['grant', $members], ['revoke', $members], ['grant', $user], ['revoke', $user]]), $data);
    }

    public function testASignUpRecordsTheGrantOfTheOwnerAndTheDefaultRolesOfItsTenantAndNotTheAdminOfItsOrganization(): void
    {
        [, $traceparent] = $this->traced('POST', '/v1/me/sign-up');
        self::signUp($this->client, $this->token);

        $changes = $this->changesOf($this->subject);
        self::assertCount(6, $changes);
        self::assertSame([], array_filter($changes, static fn(array $change): bool => str_contains($change['payload'], 'organization:')));
        self::assertIsString($changes[0]['tenant_id']);
        $tenant = Ulid::fromString($changes[0]['tenant_id']);
        self::assertEquals((object) [
            'change' => 'grant',
            'subject' => 'user:' . self::principalIdOf($this->subject)->toRfc4122(),
            'relation' => 'owner',
            'object' => 'tenant:' . $tenant,
        ], $this->assertChange($changes[0], $tenant, $this->subject, $traceparent, byService: true)->data);
    }

    public function testRemovingAMembershipRecordsItsRevocationWithItsActorSubjectAndTenant(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $leaving = StubOidcProvider::accessToken($subject);
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        StoredTenants::addOwner(self::getContainer(), $tenant, self::principalIdOf($subject));

        $this->recordedSpans()->clear();
        self::call($this->client, 'DELETE', sprintf('/v1/tenants/%s/members/%s', $tenant, self::principalIdOf($subject)->toRfc4122()), $leaving, headers: ['traceparent' => sprintf('00-%s-%s-01', self::TRACE, self::CALLER)]);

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

    public function testEachChangeOfAnOwnerRecordsTheChangedRoleAndTheGrantOrTheRevocationOfTheOwnerOnly(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: self::principalIdOf($this->subject));
        $member = self::principalIdOf(Uuid::v4()->toRfc4122());
        StoredTenants::addMember(self::getContainer(), $tenant, $member);
        $owner = sprintf('/v1/tenants/%s/owners/%s', $tenant, $member->toRfc4122());

        foreach (['PUT' => ['grant', 'member', 'owner'], 'DELETE' => ['revoke', 'owner', 'member']] as $method => [$change, $before, $after]) {
            $seen = count(TenancyRows::eventsOf(self::principalIdOf($this->subject), 'audit.events.v1'));
            [, $traceparent] = $this->traced($method, $owner);

            $written = array_slice(TenancyRows::eventsOf(self::principalIdOf($this->subject), 'audit.events.v1'), $seen);
            self::assertEqualsCanonicalizing([AccessAuditEmitter::PERMISSION_CHANGED, AuditEmitter::TYPE], array_column($written, 'type'), $method);
            foreach ($written as $row) {
                if (AccessAuditEmitter::PERMISSION_CHANGED === $row['type']) {
                    self::assertEquals((object) ['change' => $change, 'subject' => 'user:' . $member->toRfc4122(), 'relation' => 'owner', 'object' => 'tenant:' . $tenant], $this->assertChange($row, $tenant, $this->subject, $traceparent)->data);

                    continue;
                }
                $event = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($event);
                self::assertSame('user:' . self::principalIdOf($this->subject)->toRfc4122(), $event['actor'] ?? null);
                self::assertIsArray($event['data'] ?? null);
                self::assertSame(['update', 'identity.membership', ['role' => $before], ['role' => $after]], [$event['data']['action'] ?? null, $event['data']['resourceType'] ?? null, $event['data']['before'] ?? null, $event['data']['after'] ?? null]);
            }
        }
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
        $problem = self::call($this->client, 'DELETE', sprintf('/v1/tenants/%s/members/%s', $tenant, self::principalIdOf($lastSubject)->toRfc4122()), $lastOwner);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('tenant-last-owner', $problem['type'] ?? null);
        self::assertSame([], $this->changesOf($this->subject), 'The grant of the owner of the tenant whose creation failed rolled back with it.');
        self::assertSame([], $this->changesOf($lastSubject), 'The last owner keeps the tenant.');
    }

    public function testTheAdminsOfAnOrganizationAreGrantsAndRevocationsOfTheCell(): void
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $other = Uuid::v4()->toRfc4122();
        self::startSession($this->client, StubOidcProvider::accessToken($other));
        $admin = sprintf('/v1/organizations/%s/admins/%s', $organization['id'], self::principalIdOf($other)->toRfc4122());

        foreach (['PUT', 'PUT', 'DELETE'] as $method) {
            self::call($this->client, $method, $admin, $this->token);
            self::assertResponseStatusCodeSame(204);
        }

        self::assertSame([], $this->changesOf($this->subject));
        self::assertEquals(array_map(static fn(array $change): stdClass => (object) [
            'change' => $change[0],
            'subject' => 'user:' . self::principalIdOf($change[1])->toRfc4122(),
            'relation' => 'admin',
            'object' => 'organization:' . $organization['id'],
        ], [['grant', $this->subject], ['grant', $other], ['revoke', $other]]), $this->cellChangesOf($this->subject));
    }

    public function testASignUpRecordsTheAdminOfThePersonalOrganizationInTheCell(): void
    {
        self::call($this->client, 'POST', '/v1/me/sign-up', $this->token);
        self::assertResponseStatusCodeSame(200);

        $changes = $this->cellChangesOf($this->subject);
        self::assertCount(1, $changes);
        self::assertSame(['grant', 'admin'], [$changes[0]->change ?? null, $changes[0]->relation ?? null]);
    }

    /**
     * The data of the grants and revocations of the cell whose actor is the subject, each valid against its contract and
     * without a tenant.
     *
     * @return list<stdClass>
     */
    private function cellChangesOf(string $subject): array
    {
        $changes = [];
        foreach (TenancyRows::eventsOf(self::principalIdOf($subject), 'audit.events.v1') as $row) {
            if (AccessAuditEmitter::CELL_PERMISSION_CHANGED === $row['type']) {
                $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
                self::assertInstanceOf(stdClass::class, $event);
                new EventContract(dirname(__DIR__, 7) . '/contracts/events', $row['type'])->assertProduced($event);
                self::assertNull($row['tenant_id']);
                self::assertInstanceOf(stdClass::class, $event->data ?? null);
                $changes[] = $event->data;
            }
        }

        return $changes;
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
     * @phpstan-impure
     *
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
    private function assertChange(array $row, Ulid $tenant, string $actor, string $traceparent, bool $byService = false): stdClass
    {
        $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 7) . '/contracts/events', AccessAuditEmitter::PERMISSION_CHANGED)->assertProduced($event);
        self::assertSame($tenant->toRfc4122(), $row['tenant_id']);
        self::assertSame($tenant->toBase32(), $event->tenant ?? null);
        $user = 'user:' . self::principalIdOf($actor)->toRfc4122();
        self::assertSame($byService ? ['service:identity', $user] : [$user, null], [$event->actor ?? null, $event->onbehalfof ?? null]);
        self::assertIsString($event->traceparent ?? null);
        // A step of a workflow writes in a span of its own of the trace.
        $length = $byService ? 36 : 55;
        self::assertSame(substr($traceparent, 0, $length), substr($event->traceparent, 0, $length));
        self::assertInstanceOf(stdClass::class, $event->data ?? null);

        return $event;
    }
}
