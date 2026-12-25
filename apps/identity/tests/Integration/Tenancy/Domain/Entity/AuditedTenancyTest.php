<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Domain\Entity;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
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
 * The audit events of the tenants, memberships and roles of identity, as the requests of the API write them to the outbox of
 * identity_test: one per change, of the tenant it changed, with the actor and the trace of the request, the name of a
 * tenant masked, as a sign-up may name it after an email address. AuditedCellTest has those of the organizations.
 */
#[CoversClass(Tenant::class)]
#[CoversClass(Membership::class)]
#[CoversClass(Role::class)]
final class AuditedTenancyTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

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

    public function testCreatingATenantRecordsTheCreationOfTheTenantOfItsOwnerMembershipAndOfItsDefaultRolesInThatTenant(): void
    {
        $organizationId = $this->id(self::createOrganization($this->client, $this->token));
        self::assertSame([], $this->audit());

        $this->recordedSpans()->clear();
        $tenantId = $this->id(self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => 'North plots']));
        self::assertCount(1, $this->audit());
        Provisioning::complete(self::getContainer(), Ulid::fromString($tenantId));

        $events = $this->audit();
        self::assertCount(5, $events);
        $tenant = $this->assertAudited($events[0], $tenantId);
        self::assertSame(['create', 'identity.tenant', Ulid::fromString($tenantId)->toRfc4122()], [$tenant->action, $tenant->resourceType, $tenant->resourceId]);
        self::assertEquals(new stdClass(), $tenant->before);
        $created = self::object($tenant->after);
        self::assertSame(['name', 'founderId', 'status', 'provisioningRun', 'createdAt', 'organization'], array_keys((array) $created));
        self::assertSame([AuditEmitter::MASKED, self::principalIdOf($this->subject)->toRfc4122(), 'provisioning', $organizationId], [$created->name, $created->founderId, $created->status, $created->organization]);
        $membership = $this->assertAudited($events[1], $tenantId, byService: true);
        $memberships = TenancyRows::membershipsOf(Ulid::fromString($tenantId)->toRfc4122());
        self::assertSame([['user_id' => self::principalIdOf($this->subject)->toRfc4122(), 'role' => 'owner']], $memberships);
        self::assertSame(['create', 'identity.membership'], [$membership->action, $membership->resourceType]);
        self::assertEquals(new stdClass(), $membership->before);
        $joined = self::object($membership->after);
        self::assertSame(['userId', 'role', 'createdAt'], array_keys((array) $joined));
        self::assertSame([self::principalIdOf($this->subject)->toRfc4122(), 'owner'], [$joined->userId, $joined->role]);
        foreach (['administrator', 'auditor'] as $index => $default) {
            $role = $this->assertAudited($events[2 + $index], $tenantId, byService: true);
            self::assertSame(['create', 'identity.role'], [$role->action, $role->resourceType]);
            self::assertSame([$default, null, null], [self::object($role->after)->defaultRole, self::object($role->after)->name, self::object($role->after)->permissions]);
        }
        $activated = $this->assertAudited($events[4], $tenantId, byService: true);
        self::assertEquals(['update', 'identity.tenant', (object) ['status' => 'provisioning'], (object) ['status' => 'active']], [$activated->action, $activated->resourceType, $activated->before, $activated->after]);
    }

    public function testARoleRecordsItsNameAndItsPermissionsBeforeAndAfterEachChange(): void
    {
        $tenantId = $this->tenant();
        $roles = sprintf('/v1/tenants/%s/roles', $tenantId);

        $this->recordedSpans()->clear();
        $roleId = $this->id(self::call($this->client, 'POST', $roles, $this->token, ['name' => 'Volunteers', 'permissions' => ['can_view_audit_log', 'can_manage_members']]));
        $created = $this->assertAudited($this->audit()[5] ?? self::fail('The creation was not recorded.'), $tenantId);
        $this->recordedSpans()->clear();
        self::patch($this->client, $roles . '/' . $roleId, $this->token, ['name' => 'Helpers', 'permissions' => ['can_manage_members']]);
        self::assertResponseStatusCodeSame(200);
        $changed = $this->assertAudited($this->audit()[6] ?? self::fail('The change was not recorded.'), $tenantId);
        $this->recordedSpans()->clear();
        self::call($this->client, 'DELETE', $roles . '/' . $roleId, $this->token);
        self::assertResponseStatusCodeSame(204);
        $deleted = $this->assertAudited($this->audit()[7] ?? self::fail('The deletion was not recorded.'), $tenantId);

        $resource = ['identity.role', Ulid::fromString($roleId)->toRfc4122()];
        self::assertSame([['create', ...$resource], ['update', ...$resource], ['delete', ...$resource]], array_map(static fn(stdClass $data): array => [$data->action, $data->resourceType, $data->resourceId], [$created, $changed, $deleted]));
        $after = self::object($created->after);
        self::assertSame([null, 'Volunteers', ['can_manage_members', 'can_view_audit_log']], [$after->defaultRole, $after->name, $after->permissions]);
        self::assertEquals((object) ['name' => 'Volunteers', 'permissions' => ['can_manage_members', 'can_view_audit_log']], $changed->before);
        self::assertEquals((object) ['name' => 'Helpers', 'permissions' => ['can_manage_members']], $changed->after);
        $before = self::object($deleted->before);
        self::assertSame(['Helpers', ['can_manage_members']], [$before->name, $before->permissions]);
        self::assertCount(8, $this->audit());
    }

    public function testAGroupRecordsItsNameAndMasksItsDescriptionAndItsMembersAreNoDataChange(): void
    {
        $tenantId = $this->tenant();
        $groups = sprintf('/v1/tenants/%s/groups', $tenantId);
        $groupId = $this->id(self::call($this->client, 'POST', $groups, $this->token, ['name' => 'Pruners', 'description' => 'Ask Sam.']));
        self::patch($this->client, $groups . '/' . $groupId, $this->token, ['name' => 'Orchard', 'description' => 'Ask Kim.']);
        self::assertResponseStatusCodeSame(200);
        self::call($this->client, 'PUT', sprintf('%s/%s/members/%s', $groups, $groupId, self::principalIdOf($this->subject)->toRfc4122()), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::call($this->client, 'DELETE', $groups . '/' . $groupId . '?confirm=true', $this->token);
        self::assertResponseStatusCodeSame(204);

        $events = array_slice($this->audit(), 5);
        self::assertCount(3, $events, 'A member who joins is a permission change only.');
        [$created, $changed, $deleted] = array_map(static fn(array $event): stdClass => self::object($event['event']->data ?? null), $events);
        $resource = ['identity.group', Ulid::fromString($groupId)->toRfc4122()];
        self::assertSame([['create', ...$resource], ['update', ...$resource], ['delete', ...$resource]], array_map(static fn(stdClass $data): array => [$data->action, $data->resourceType, $data->resourceId], [$created, $changed, $deleted]));
        self::assertSame(['name', 'description', 'createdAt'], array_keys((array) self::object($created->after)));
        self::assertEquals((object) ['name' => 'Pruners', 'description' => AuditEmitter::MASKED], $changed->before);
        self::assertEquals((object) ['name' => 'Orchard', 'description' => AuditEmitter::MASKED], $changed->after);
        self::assertSame('Orchard', self::object($deleted->before)->name);
        foreach ($events as $event) {
            self::assertStringNotContainsString('Ask', $event['payload']);
        }
    }

    public function testRenamingATenantRecordsThatItsMaskedNameChangedAndNothingElse(): void
    {
        $tenantId = $this->tenant();

        $this->recordedSpans()->clear();
        $this->rename($tenantId, 'South plots', '"1"');
        self::assertResponseStatusCodeSame(200);

        $events = array_slice($this->audit(), 5);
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
        $this->rename($tenantId, 'South plots', '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertCount(6, $this->audit());
    }

    public function testACommandThatFailsRecordsNothing(): void
    {
        $organizationId = $this->id(self::createOrganization($this->client, $this->token));
        FailAfterTenantInsert::$armed = true;
        self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $this->token, ['name' => 'North plots']);
        self::assertResponseStatusCodeSame(500);
        FailAfterTenantInsert::$armed = false;
        $tenantId = $this->tenant();

        $this->rename($tenantId, ' ', '"1"');
        self::assertResponseStatusCodeSame(422);

        self::assertSame(['identity.tenant', 'identity.membership', 'identity.role', 'identity.role', 'identity.tenant'], array_map(static fn(array $event): mixed => self::object($event['event']->data ?? null)->resourceType, $this->audit()));
    }

    public function testASignUpRecordsItsTenantMembershipAndRolesWithoutTheEmailItNamedTheTenantAfter(): void
    {
        self::signUp($this->client, $this->token);
        $organizationId = TenancyRows::personalOrganizationsOf(self::principalIdOf($this->subject))[0]['id'] ?? null;
        self::assertIsString($organizationId);
        self::assertSame(self::EMAIL, TenancyRows::tenantsOf($organizationId)[0]['name'] ?? null);

        $events = $this->audit();
        self::assertSame(['identity.tenant', 'identity.membership', 'identity.role', 'identity.role', 'identity.tenant'], array_map(static fn(array $event): mixed => self::object($event['event']->data ?? null)->resourceType, $events));
        foreach ($events as $event) {
            self::assertStringNotContainsString('@', $event['payload']);
        }
    }

    /**
     * Checks an audit event against its contract and the request that wrote it, and answers its data.
     *
     * @param array{row: array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}, event: stdClass, payload: string} $event
     */
    private function assertAudited(array $event, string $tenantId, bool $byService = false): stdClass
    {
        new EventContract(dirname(__DIR__, 7) . '/contracts/events', AuditEmitter::TYPE)->assertProduced($event['event']);
        self::assertSame('audit.events.v1', $event['row']['topic']);
        self::assertSame(Ulid::fromString($tenantId)->toRfc4122(), $event['row']['tenant_id']);
        self::assertSame($tenantId, $event['event']->tenant);
        $user = 'user:' . self::principalIdOf($this->subject)->toRfc4122();
        self::assertSame($byService ? ['service:identity', $user] : [$user, null], [$event['event']->actor, $event['event']->onbehalfof ?? null]);
        $servers = array_values(array_filter($this->recordedSpans()->spans(), static fn(SpanDataInterface $span): bool => SpanKind::KIND_SERVER === $span->getKind()));
        $server = end($servers);
        self::assertInstanceOf(SpanDataInterface::class, $server);
        self::assertIsString($event['event']->traceparent);
        // A step of a workflow writes in a span of its own of the trace.
        self::assertStringStartsWith($byService ? sprintf('00-%s-', $server->getTraceId()) : sprintf('00-%s-%s-', $server->getTraceId(), $server->getSpanId()), $event['event']->traceparent);

        return self::object($event['event']->data ?? null);
    }

    private static function object(mixed $value): stdClass
    {
        self::assertInstanceOf(stdClass::class, $value);

        return $value;
    }

    /**
     * The audit events of data changes whose actor is the user of the test, in the order they were written.
     *
     * @phpstan-impure
     *
     * @return list<array{row: array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}, event: stdClass, payload: string}>
     */
    private function audit(): array
    {
        $events = [];
        foreach (TenancyRows::eventsOf(self::principalIdOf($this->subject), 'audit.events.v1') as $row) {
            if (AuditEmitter::TYPE !== $row['type']) {
                continue;
            }
            $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            $events[] = ['row' => $row, 'event' => $event, 'payload' => $row['payload']];
        }

        return $events;
    }

    private function tenant(): string
    {
        $organizationId = $this->id(self::createOrganization($this->client, $this->token));

        return $this->id(self::createTenant($this->client, $this->token, $organizationId));
    }

    private function rename(string $tenantId, string $name, string $etag): void
    {
        self::patch($this->client, '/v1/tenants/' . $tenantId, $this->token, ['name' => $name], $etag);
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
