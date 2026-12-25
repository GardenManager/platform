<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\SyncGroupAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncRoleAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncTenantAccessCommand;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\GrantingTenants;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\ResumeTenantProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\SuspendTenantProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemAccessGrants;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\OperatedTenant;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\StoredMemberTenantStatuses;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantResumptionSteps;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantRunStep;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantSuspensionSteps;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\WorkflowTenantSuspension;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\Suspension;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * PUT and DELETE /v1/cell/tenants/{id}/suspension against the PostgreSQL and the OpenFGA of the test run, with the steps of
 * their workflows run in the process. The tenant has an owner, a member with a role, and a group with a role.
 */
#[CoversClass(SuspendTenantProcessor::class)]
#[CoversClass(ResumeTenantProcessor::class)]
#[CoversClass(OperatedTenant::class)]
#[CoversClass(StoredMemberTenantStatuses::class)]
#[CoversClass(WorkflowTenantSuspension::class)]
#[CoversClass(TenantSuspensionSteps::class)]
#[CoversClass(TenantResumptionSteps::class)]
#[CoversClass(TenantRunStep::class)]
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(GrantingTenants::class)]
#[CoversClass(SystemAccessGrants::class)]
final class TenantSuspensionApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $operator;
    private string $owner;
    private string $member;
    private Ulid $tenant;
    private Ulid $group;
    private Ulid $role;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$this->operator, $this->owner, $this->member] = array_map(static fn(): string => StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'jo@example.com', 'email_verified' => true]), range(1, 3));
        foreach ([$this->operator, $this->owner, $this->member] as $token) {
            self::startSession($this->client, $token);
        }
        $organization = self::createOrganization($this->client, $this->owner);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->owner, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);
        $this->tenant = Ulid::fromString($tenant['id']);
        $member = AuthorizationTuples::principalOf($this->member);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);
        AuthorizationTuples::operator(self::getContainer(), AuthorizationTuples::principalOf($this->operator));

        $prefix = sprintf('/v1/tenants/%s', $this->tenant);
        $group = self::call($this->client, 'POST', $prefix . '/groups', $this->owner, ['name' => 'Pruners', 'description' => '']);
        $role = self::call($this->client, 'POST', $prefix . '/roles', $this->owner, ['name' => 'Volunteers', 'permissions' => ['can_view_audit_log']]);
        self::assertIsString($group['id'] ?? null);
        self::assertIsString($role['id'] ?? null);
        [$this->group, $this->role] = [Ulid::fromString($group['id']), Ulid::fromString($role['id'])];
        foreach ([sprintf('/groups/%s/members/%s', $this->group, $member), sprintf('/roles/%s/members/%s', $this->role, $member), sprintf('/roles/%s/groups/%s', $this->role, $this->group)] as $path) {
            self::call($this->client, 'PUT', $prefix . $path, $this->owner);
            self::assertResponseStatusCodeSame(204);
        }
    }

    protected function tearDown(): void
    {
        AuthorizationTuples::removeOperator(self::getContainer(), AuthorizationTuples::principalOf($this->operator));
        parent::tearDown();
    }

    public function testAfterASuspensionMembersGetItsProblemWithNoTupleLeftAndAResumptionRestoresTheirAccess(): void
    {
        $before = $this->tuples();
        self::assertSame([9, 2, 3], array_map(count(...), $before), 'The tenant, its group and its role.');

        $this->suspension('PUT', $this->operator);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $this->assertRefused('tenant-suspended', 403, $this->owner, $this->member);

        self::assertSame([true, true], Suspension::complete(self::getContainer(), $this->tenant, Suspension::SUSPENSION));

        self::assertSame([[], [], []], $this->tuples());
        $this->assertRefused('tenant-suspended', 403, $this->owner, $this->member);
        $stranger = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $this->assertRefused('tenant-access-revoked', 403, $stranger, $this->operator);
        self::assertSame(['suspended'], array_column(TenancyRows::tenantsOf($this->organization()), 'status'));
        self::assertCount(2, TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'The memberships stay for the resumption.');

        $this->suspension('DELETE', $this->operator);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([true, true], Suspension::complete(self::getContainer(), $this->tenant, Suspension::RESUMPTION));

        self::assertSame($before, $this->tuples());
        foreach ([$this->owner, $this->member] as $token) {
            self::assertSame(['tenantId' => (string) $this->tenant], $this->probe($token));
        }
    }

    public function testAnAdminOfTheOrganizationWithoutAMembershipLearnsTheStatusToo(): void
    {
        $admin = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        StoredTenants::addOrganizationAdmin(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($admin));
        $this->suspension('PUT', $this->operator);
        Suspension::complete(self::getContainer(), $this->tenant, Suspension::SUSPENSION);

        $this->assertRefused('tenant-suspended', 403, $admin);
    }

    public function testNeitherTheProjectorNorTheReconcileNorALateGrantRestoresTheAccessOfASuspendedTenant(): void
    {
        $this->suspension('PUT', $this->operator);
        Suspension::complete(self::getContainer(), $this->tenant, Suspension::SUSPENSION);

        $this->inTenant(function (): void {
            $commands = self::getContainer()->get(CommandBus::class);
            self::assertInstanceOf(CommandBus::class, $commands);
            $identity = Principal::service('identity');
            $commands->dispatch(new SyncTenantAccessCommand($identity, $this->tenant));
            $commands->dispatch(new SyncRoleAccessCommand($identity, $this->tenant, $this->role));
            $commands->dispatch(new SyncGroupAccessCommand($identity, $this->tenant, $this->group));
        });
        self::assertSame([[], [], []], $this->tuples());

        // As a command would that committed before the suspension and writes its grants after it.
        $this->inTenant(function (): void {
            [$access, $roleAccess, $memberships, $roles, $assignments, $groups] = array_map(self::getContainer()->get(...), [TenancyAccess::class, RoleAccess::class, MembershipRepository::class, RoleRepository::class, RoleAssignmentRepository::class, GroupRepository::class]);
            self::assertInstanceOf(TenancyAccess::class, $access);
            self::assertInstanceOf(RoleAccess::class, $roleAccess);
            self::assertInstanceOf(MembershipRepository::class, $memberships);
            self::assertInstanceOf(RoleRepository::class, $roles);
            self::assertInstanceOf(RoleAssignmentRepository::class, $assignments);
            self::assertInstanceOf(GroupRepository::class, $groups);
            $operator = Principal::user(AuthorizationTuples::principalOf($this->operator));
            $role = $roles->find($this->tenant, $this->role);
            $group = $groups->find($this->tenant, $this->group);
            self::assertNotNull($role);
            self::assertNotNull($group);
            $access->grantAfterCommit($role, $group, ...$memberships->ofTenantForShare($this->tenant));
            $roleAccess->grantAfterCommit($operator, $role, $role->permissions());
            $member = $memberships->ofUser($this->tenant, AuthorizationTuples::principalOf($this->member));
            self::assertNotNull($member);
            $access->demoteNow($member);
            foreach ($assignments->ofRoleForShare($this->tenant, $this->role) as $assignment) {
                $roleAccess->assignAfterCommit($operator, $assignment);
            }
        });
        self::assertSame([[], [], []], $this->tuples());

        self::bootKernel();
        $reconcile = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('identity:authz:reconcile'));
        self::assertSame(0, $reconcile->execute([]), $reconcile->getDisplay());
        self::assertStringNotContainsString((string) $this->tenant, $reconcile->getDisplay());
        self::assertSame([[], [], []], $this->tuples());
    }

    public function testAnOperatorWhoResumesBeforeTheSuspensionEndedLeavesTheAccessAsItWas(): void
    {
        $before = $this->tuples();
        $this->suspension('PUT', $this->operator);
        $suspension = Provisioning::start(self::getContainer(), $this->tenant, Suspension::SUSPENSION);
        $this->suspension('DELETE', $this->operator);
        $resumption = Provisioning::start(self::getContainer(), $this->tenant, Suspension::RESUMPTION);

        self::assertSame([true, true], Suspension::run(self::getContainer(), $resumption, Suspension::RESUMPTION));
        self::assertSame([false, false], Suspension::run(self::getContainer(), $suspension, Suspension::SUSPENSION), 'A late run finds another one in its place.');

        self::assertSame($before, $this->tuples());
        self::assertSame([OutboxTenancyEvents::TENANT_RESUMED], $this->events());
    }

    public function testTheEventsAndTheAuditLogNameTheOperator(): void
    {
        $this->suspension('PUT', $this->operator);
        $this->suspension('PUT', $this->operator);
        self::assertSame([], $this->events(), 'Other services learn of the suspension once the access is gone.');
        Suspension::complete(self::getContainer(), $this->tenant, Suspension::SUSPENSION);
        $this->suspension('PUT', $this->operator);
        $this->suspension('DELETE', $this->operator);
        Suspension::complete(self::getContainer(), $this->tenant, Suspension::RESUMPTION);
        $this->suspension('DELETE', $this->operator);

        self::assertSame([OutboxTenancyEvents::TENANT_SUSPENDED, OutboxTenancyEvents::TENANT_RESUMED], $this->events());
        $operator = AuthorizationTuples::principalOf($this->operator);
        $events = TenancyRows::eventsOf($operator, 'identity.events.v1', $this->tenant);
        self::assertSame([2, 3], array_column($events, 'aggregate_version'));
        foreach ($events as $event) {
            self::assertSame($this->tenant->toRfc4122(), $event['aggregateid']);
            $payload = json_decode($event['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $payload);
            new EventContract(dirname(__DIR__, 8) . '/contracts/events', $event['type'])->assertProduced($payload);
            self::assertSame(['service:identity', 'user:' . $operator->toRfc4122()], [$payload->actor ?? null, $payload->onbehalfof ?? null]);
        }
        $changes = array_filter(TenancyRows::eventsOf($operator, 'audit.events.v1', $this->tenant), static fn(array $event): bool => 'audit.data.changed.v1' === $event['type']);
        $statuses = [];
        foreach ($changes as $event) {
            $payload = json_decode($event['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertIsArray($payload['data'] ?? null);
            if (is_array($payload['data']['after'] ?? null) && isset($payload['data']['after']['status'])) {
                $statuses[] = $payload['data']['after']['status'];
            }
        }
        self::assertSame(['suspended', 'active'], $statuses);
        self::assertCount(3, array_filter(TenancyRows::workflowsOf($this->tenant), static fn(string $id): bool => !str_starts_with($id, 'tenant-provisioning/')), 'The request while the first run was at work took its place.');
    }

    public function testNobodyButTheOperatorSuspendsATenantAndTheDenialIsAFactOfTheCell(): void
    {
        $member = AuthorizationTuples::principalOf($this->owner);
        foreach (['PUT', 'DELETE'] as $method) {
            $problem = $this->suspension($method, $this->owner);

            self::assertResponseStatusCodeSame(403);
            self::assertSame('permission-denied', $problem['type'] ?? null);
        }

        self::assertSame(['active'], array_column(TenancyRows::tenantsOf($this->organization()), 'status'));
        $denials = array_values(array_filter(TenancyRows::eventsOf($member, 'audit.events.v1'), static fn(array $event): bool => str_contains($event['type'], 'access.denied')));
        self::assertSame([['audit.cell-access.denied.v1', null], ['audit.cell-access.denied.v1', null]], array_map(static fn(array $event): array => [$event['type'], $event['tenant_id']], $denials));
    }

    public function testATenantThatIsNotActiveIsAConflictAndAnUnknownOneNotFound(): void
    {
        $provisioning = StoredTenants::create(self::getContainer(), TenantStatus::Provisioning);
        $conflict = self::call($this->client, 'PUT', sprintf('/v1/cell/tenants/%s/suspension', $provisioning), $this->operator);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('tenant-status-transition-not-allowed', $conflict['type'] ?? null);

        $unknown = self::call($this->client, 'PUT', sprintf('/v1/cell/tenants/%s/suspension', new Ulid()), $this->operator);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('tenant-not-found', $unknown['type'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function suspension(string $method, string $token): array
    {
        return self::call($this->client, $method, sprintf('/v1/cell/tenants/%s/suspension', $this->tenant), $token);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function probe(string $token): array
    {
        return self::call($this->client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $this->tenant), $token);
    }

    private function assertRefused(string $type, int $status, string ...$tokens): void
    {
        foreach ($tokens as $token) {
            $problem = $this->probe($token);

            self::assertResponseStatusCodeSame($status);
            self::assertSame($type, $problem['type'] ?? null);
        }
    }

    /**
     * @return list<list<string>> the tuples of the tenant, of its group and of its role
     */
    private function tuples(): array
    {
        return array_map(static fn(string $object): array => TupleReads::of(self::getContainer(), $object), [
            'tenant:' . $this->tenant,
            sprintf('group:%s/%s', $this->tenant, $this->group),
            sprintf('role:%s/%s', $this->tenant, $this->role),
        ]);
    }

    /**
     * @return list<string> the types of the events of the tenant about its suspension
     */
    private function events(): array
    {
        return array_values(array_intersect(array_column(TenancyRows::eventsOfService('identity', $this->tenant), 'type'), [OutboxTenancyEvents::TENANT_SUSPENDED, OutboxTenancyEvents::TENANT_RESUMED]));
    }

    private function organization(): string
    {
        $organizations = array_values(array_unique(array_column(TenancyRows::organizationOf($this->tenant), 'organization_id')));
        self::assertCount(1, $organizations);

        return $organizations[0];
    }

    private function inTenant(callable $work): void
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        $context->enter($this->tenant);
        try {
            $transaction->run($work);
        } finally {
            $context->reset();
        }
    }
}
