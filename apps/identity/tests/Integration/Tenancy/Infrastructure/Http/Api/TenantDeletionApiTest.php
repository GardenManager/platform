<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\TenantData;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Console\PurgeDeletedTenantsCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CellTenantProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\DeleteAnyTenantProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\DeleteTenantProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\RecordedTenantAnswers;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemDeletedTenants;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantDeletionSteps;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\WorkflowTenantDeletion;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\Deletion;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\Suspension;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * PUT …/tenants/{id}/deletion of an organization and of the cell against the PostgreSQL and the OpenFGA of the test run,
 * with the steps of the workflow run in the process. The tenant is that of a sign-up, with a second member who has a role
 * and is in a group with a role, and an open invitation.
 */
#[CoversClass(DeleteTenantProcessor::class)]
#[CoversClass(DeleteAnyTenantProcessor::class)]
#[CoversClass(CellTenantProvider::class)]
#[CoversClass(WorkflowTenantDeletion::class)]
#[CoversClass(TenantDeletionSteps::class)]
#[CoversClass(TenantData::class)]
#[CoversClass(RecordedTenantAnswers::class)]
#[CoversClass(SystemDeletedTenants::class)]
#[CoversClass(PurgeDeletedTenantsCommand::class)]
final class TenantDeletionApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private const string NAME = 'Jo Example';

    private KernelBrowser $client;
    private string $operator;
    private string $owner;
    private string $member;
    private string $organization;
    private Ulid $tenant;
    private Ulid $group;
    private Ulid $role;

    protected function setUp(): void
    {
        self::selfSignUp(true);
        $this->client = self::createClient();
        [$this->operator, $this->owner, $this->member] = array_map(static fn(): string => StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => self::NAME, 'email' => 'jo@example.com', 'email_verified' => true]), range(1, 3));
        foreach ([$this->operator, $this->owner, $this->member] as $token) {
            self::startSession($this->client, $token);
        }
        $organization = self::signUp($this->client, $this->owner);
        self::assertIsString($organization['id'] ?? null);
        $this->organization = $organization['id'];
        $this->tenant = Ulid::fromString(TenancyRows::tenantsOf(Ulid::fromString($this->organization)->toRfc4122())[0]['tenant_id'] ?? '');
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
        self::call($this->client, 'POST', $prefix . '/invitations', $this->owner, ['email' => 'sam@example.com']);
        self::assertResponseStatusCodeSame(201);
    }

    protected function tearDown(): void
    {
        AuthorizationTuples::removeOperator(self::getContainer(), AuthorizationTuples::principalOf($this->operator));
        parent::tearDown();
    }

    public function testNoRowAndNoTupleNamesADeletedTenantAndItsPersonalOrganizationIsGone(): void
    {
        self::assertNotSame([], array_filter($this->tuples()));

        $this->delete($this->owner);
        self::assertResponseStatusCodeSame(202);
        self::assertSame('', $this->client->getResponse()->getContent());
        foreach ([$this->owner, $this->member] as $token) {
            self::assertSame('tenant-deleting', $this->probe($token)['type'] ?? null);
            self::assertResponseStatusCodeSame(410);
        }

        Deletion::complete(self::getContainer(), $this->tenant);

        self::assertSame([], array_merge(...$this->tuples()));
        self::assertSame([], array_values(array_diff($this->tablesNaming($this->tenant), self::INFRASTRUCTURE)), 'Only what the relay, the starter and the purge delete is left.');
        self::assertSame([], $this->tablesNaming(Ulid::fromString($this->organization), without: ['outbox', 'workflow_start']));
        self::assertSame('tenant-access-revoked', $this->probe($this->owner)['type'] ?? null);

        // As the relay does with what it published, and the starter with what it started.
        TenancyRows::publishOutboxOf($this->tenant);
        self::bootKernel();
        $purge = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('identity:tenants:purge'));
        self::assertSame(0, $purge->execute([]), $purge->getDisplay());
        self::assertSame([], $this->tablesNaming($this->tenant));
    }

    public function testTheUserOfADeletedPersonalTenantSignsUpAgain(): void
    {
        $this->delete($this->owner);
        Deletion::complete(self::getContainer(), $this->tenant);

        $organization = self::signUp($this->client, $this->owner);

        self::assertNotSame($this->organization, $organization['id'] ?? null);
        $tenants = self::call($this->client, 'GET', '/v1/me/tenants', $this->owner)['items'] ?? null;
        self::assertIsArray($tenants);
        self::assertSame(['active'], array_column($tenants, 'status'));
    }

    public function testAnOrganizationThatStillOwnsATenantStays(): void
    {
        $other = self::createTenant($this->client, $this->owner, $this->organization, ['name' => 'South plots']);
        self::assertIsString($other['id'] ?? null);

        $this->delete($this->owner);
        Deletion::complete(self::getContainer(), $this->tenant);

        self::assertCount(1, TenancyRows::personalOrganizationsOf(AuthorizationTuples::principalOf($this->owner)));
        self::assertSame([AuthorizationTuples::principalOf($this->owner)->toRfc4122()], TenancyRows::adminsOf(Ulid::fromString($this->organization)->toRfc4122()));
        self::assertSame(['tenantId' => $other['id']], self::call($this->client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $other['id']), $this->owner));
    }

    public function testOtherServicesLearnOfTheDeletionAloneAndTheAuditLogOfEverythingThatWent(): void
    {
        $user = AuthorizationTuples::principalOf($this->owner);
        $before = count(TenancyRows::eventsOf($user));

        $this->delete($this->owner);
        self::assertNotContains(OutboxTenancyEvents::TENANT_DELETED, array_column(TenancyRows::eventsOfService('identity', $this->tenant), 'type'), 'Other services learn of it once the tenant is gone.');
        Deletion::complete(self::getContainer(), $this->tenant);

        $events = array_slice(TenancyRows::eventsOf($user), $before);
        $facts = array_values(array_filter($events, static fn(array $event): bool => 'identity.events.v1' === $event['topic']));
        self::assertSame([OutboxTenancyEvents::TENANT_DELETED, OutboxTenancyEvents::ORGANIZATION_DELETED], array_column($facts, 'type'));
        self::assertSame([$this->tenant->toRfc4122(), null], array_column($facts, 'tenant_id'));
        foreach ($facts as $event) {
            $payload = json_decode($event['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $payload);
            new EventContract(dirname(__DIR__, 8) . '/contracts/events', $event['type'])->assertProduced($payload);
            self::assertSame(['service:identity', 'user:' . $user->toRfc4122()], [$payload->actor ?? null, $payload->onbehalfof ?? null]);
        }
        $changes = [];
        foreach ($events as $event) {
            $payload = json_decode($event['payload'], true, flags: JSON_THROW_ON_ERROR);
            $data = is_array($payload) ? $payload['data'] ?? null : null;
            self::assertIsArray($data);
            $change = match ($event['type']) {
                'audit.data.changed.v1', 'audit.cell-data.changed.v1' => [$data['action'] ?? null, $data['resourceType'] ?? null],
                'audit.permission.changed.v1', 'audit.cell-permission.changed.v1' => [$data['change'] ?? null, $data['relation'] ?? null],
                default => null,
            };
            if (null !== $change) {
                self::assertContainsOnlyString($change);
                $changes[] = implode(' ', $change);
            }
        }
        $counted = array_count_values($changes);
        ksort($counted);
        self::assertSame([
            'delete identity.group' => 1,
            'delete identity.invitation' => 1,
            'delete identity.membership' => 2,
            'delete identity.organization' => 1,
            'delete identity.role' => 3,
            'delete identity.tenant' => 1,
            'revoke admin' => 1,
            'revoke assignee' => 2,
            'revoke can_manage_groups' => 1,
            'revoke can_manage_members' => 1,
            'revoke can_manage_roles' => 1,
            'revoke can_view_audit_log' => 3,
            'revoke member' => 2,
            'revoke owner' => 1,
            'update identity.tenant' => 1,
        ], $counted);
    }

    public function testALargeTenantGoesInBatches(): void
    {
        TenancyRows::assignToNewGroups($this->tenant, $this->role, 150);

        $this->delete($this->owner);

        self::assertSame(2, Deletion::complete(self::getContainer(), $this->tenant), '300 rows and those of the set-up go 200 at a time.');
        self::assertSame([], array_values(array_diff($this->tablesNaming($this->tenant), self::INFRASTRUCTURE)));
    }

    public function testADeletionThatFailedBeforeThePointOfNoReturnGivesTheTenantItsAccessBack(): void
    {
        $before = $this->tuples();
        $this->delete($this->owner);
        $start = Deletion::start(self::getContainer(), $this->tenant);
        Deletion::step(self::getContainer(), $start, 'delete-access');
        self::assertSame([], array_merge(...$this->tuples()));

        self::assertSame([true], Deletion::step(self::getContainer(), $start, 'cancel'));

        self::assertSame($before, $this->tuples());
        self::assertSame(['tenantId' => (string) $this->tenant], $this->probe($this->member));
        self::assertSame(['replaced'], Deletion::step(self::getContainer(), $start, 'remove-data'), 'A late step finds the run ended.');
        self::assertCount(2, TenancyRows::membershipsOf($this->tenant->toRfc4122()));
    }

    public function testPastThePointOfNoReturnNothingGivesTheTenantBackAndAnotherRunGoesOn(): void
    {
        $this->delete($this->owner);
        $first = Deletion::start(self::getContainer(), $this->tenant);
        Deletion::step(self::getContainer(), $first, 'delete-access');
        self::assertSame(['done', 'done'], Deletion::step(self::getContainer(), $first, 'remove-data', repeated: true));
        self::assertSame([false], Deletion::step(self::getContainer(), $first, 'cancel'));

        $this->delete($this->operator, sprintf('/v1/cell/tenants/%s/deletion', $this->tenant));
        self::assertResponseStatusCodeSame(202);

        self::assertSame([false], Deletion::step(self::getContainer(), $first, 'remove-tenant'), 'The lost run finds another one in its place.');
        Deletion::complete(self::getContainer(), $this->tenant);
        self::assertSame([], TenancyRows::personalOrganizationsOf(AuthorizationTuples::principalOf($this->owner)));
    }

    public function testASuspendedTenantIsDeletedAndTheSuspensionStops(): void
    {
        self::call($this->client, 'PUT', sprintf('/v1/cell/tenants/%s/suspension', $this->tenant), $this->operator);
        $suspension = Provisioning::start(self::getContainer(), $this->tenant, Suspension::SUSPENSION);

        $this->delete($this->owner);

        self::assertResponseStatusCodeSame(202);
        self::assertSame([false, false], Suspension::run(self::getContainer(), $suspension, Suspension::SUSPENSION));
        self::call($this->client, 'DELETE', sprintf('/v1/cell/tenants/%s/suspension', $this->tenant), $this->operator);
        self::assertResponseStatusCodeSame(409);
        Deletion::complete(self::getContainer(), $this->tenant);
        self::assertSame([], array_merge(...$this->tuples()));
    }

    public function testUndoingADeletionFinishesTheSuspensionThatItReplaced(): void
    {
        self::call($this->client, 'PUT', sprintf('/v1/cell/tenants/%s/suspension', $this->tenant), $this->operator);
        $this->delete($this->owner);

        self::assertSame([true], Deletion::step(self::getContainer(), Deletion::start(self::getContainer(), $this->tenant), 'cancel'));

        self::assertNotSame([], array_merge(...$this->tuples()), 'The suspension that was replaced did not run.');
        self::assertSame([true, true], Suspension::complete(self::getContainer(), $this->tenant, Suspension::SUSPENSION));
        self::assertSame([], array_merge(...$this->tuples()));
        self::assertSame('tenant-suspended', $this->probe($this->member)['type'] ?? null);
        self::assertContains(OutboxTenancyEvents::TENANT_SUSPENDED, $this->facts());
    }

    public function testUndoingADeletionFinishesTheResumptionThatItReplaced(): void
    {
        $before = $this->tuples();
        self::call($this->client, 'PUT', sprintf('/v1/cell/tenants/%s/suspension', $this->tenant), $this->operator);
        Suspension::complete(self::getContainer(), $this->tenant, Suspension::SUSPENSION);
        self::call($this->client, 'DELETE', sprintf('/v1/cell/tenants/%s/suspension', $this->tenant), $this->operator);
        $this->delete($this->owner);

        self::assertSame([true], Deletion::step(self::getContainer(), Deletion::start(self::getContainer(), $this->tenant), 'cancel'));

        self::assertSame([true, true], Suspension::complete(self::getContainer(), $this->tenant, Suspension::RESUMPTION));
        self::assertSame($before, $this->tuples());
        self::assertContains(OutboxTenancyEvents::TENANT_RESUMED, $this->facts());
    }

    public function testAnAttemptThatComesAfterThePurgeStillRemovesThePersonalOrganization(): void
    {
        $this->delete($this->owner);
        $start = Deletion::start(self::getContainer(), $this->tenant);
        foreach (['delete-access', 'remove-data', 'remove-tenant'] as $step) {
            Deletion::step(self::getContainer(), $start, $step);
        }
        $purge = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('identity:tenants:purge'));
        self::assertSame(0, $purge->execute([]), $purge->getDisplay());

        self::assertSame([true], Deletion::step(self::getContainer(), $start, 'remove-tenant'), 'The record of the first attempt is gone.');
        Deletion::step(self::getContainer(), $start, 'remove-organization');

        self::assertSame([], TenancyRows::personalOrganizationsOf(AuthorizationTuples::principalOf($this->owner)));
    }

    public function testOtherServicesNeverLearnOfATenantThatWasNeverActive(): void
    {
        $created = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $this->organization), $this->owner, ['name' => 'South plots']);
        self::assertIsString($created['id'] ?? null);
        $this->tenant = Ulid::fromString($created['id']);

        $this->delete($this->owner, name: 'South plots');
        self::assertResponseStatusCodeSame(202);
        Deletion::complete(self::getContainer(), $this->tenant);

        self::assertSame([], $this->facts());
        self::assertSame([], array_values(array_diff($this->tablesNaming($this->tenant), self::INFRASTRUCTURE)));
    }

    public function testTheNameHasToConfirmTheDeletion(): void
    {
        foreach (['Jo Exampel' => 'tenant-name-not-confirmed', ' ' => 'validation-failed'] as $name => $type) {
            $problem = $this->delete($this->owner, name: $name);

            self::assertResponseStatusCodeSame(422);
            self::assertSame($type, $problem['type'] ?? null);
        }
        self::assertSame(['tenantId' => (string) $this->tenant], $this->probe($this->owner));
    }

    public function testNeitherAnOwnerWhoIsNoAdminOfTheOrganizationNorAnAdminOfAnotherOneDeletesTheTenant(): void
    {
        self::call($this->client, 'PUT', sprintf('/v1/tenants/%s/owners/%s', $this->tenant, AuthorizationTuples::principalOf($this->member)), $this->owner);
        self::assertResponseStatusCodeSame(204);
        $this->delete($this->member);
        self::assertResponseStatusCodeSame(403);

        $foreign = self::createOrganization($this->client, $this->member);
        self::assertIsString($foreign['id'] ?? null);
        $problem = $this->delete($this->member, sprintf('/v1/organizations/%s/tenants/%s/deletion', $foreign['id'], $this->tenant));
        self::assertResponseStatusCodeSame(404);
        self::assertSame('tenant-not-found', $problem['type'] ?? null);

        $this->delete($this->owner, sprintf('/v1/cell/tenants/%s/deletion', $this->tenant));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['tenantId' => (string) $this->tenant], $this->probe($this->owner));
    }

    public function testTheOperatorSeesATenantInWhateverStatusAndTheReadIsAFactOfTheCell(): void
    {
        $failed = StoredTenants::create(self::getContainer(), TenantStatus::Failed, name: 'South plots');

        $tenant = self::call($this->client, 'GET', '/v1/cell/tenants/' . $failed, $this->operator);

        self::assertResponseIsSuccessful();
        self::assertSame(['South plots', 'failed'], [$tenant['name'] ?? null, $tenant['status'] ?? null]);
        $reads = array_values(array_filter(TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->operator), 'audit.events.v1'), static fn(array $event): bool => 'audit.cell-resource.read.v1' === $event['type']));
        self::assertCount(1, $reads);
        self::assertStringContainsString($failed->toRfc4122(), $reads[0]['payload']);
        self::assertStringNotContainsString('South plots', $reads[0]['payload']);

        self::call($this->client, 'GET', '/v1/cell/tenants/' . $failed, $this->owner);
        self::assertResponseStatusCodeSame(403);
        self::call($this->client, 'GET', '/v1/cell/tenants/' . new Ulid(), $this->operator);
        self::assertResponseStatusCodeSame(404);
    }

    private const array INFRASTRUCTURE = ['outbox', 'workflow_start', 'activity_execution', 'inbox'];

    /**
     * @return array<array-key, mixed>
     */
    private function delete(string $token, ?string $uri = null, string $name = self::NAME): array
    {
        return self::call($this->client, 'PUT', $uri ?? sprintf('/v1/organizations/%s/tenants/%s/deletion', $this->organization, $this->tenant), $token, ['name' => $name]);
    }

    /**
     * @return list<string> the types of the events about the tenant that other services got
     */
    private function facts(): array
    {
        return array_values(array_filter(array_column(TenancyRows::eventsOfService('identity', $this->tenant), 'type'), static fn(string $type): bool => str_starts_with($type, 'identity.')));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function probe(string $token): array
    {
        return self::call($this->client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $this->tenant), $token);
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
     * @param list<string> $without
     *
     * @return list<string> the tables with a row that names the id in either form
     */
    private function tablesNaming(Ulid $id, array $without = []): array
    {
        $tables = array_keys(array_filter(TenancyRows::everything(), static fn(string $rows): bool => str_contains($rows, $id->toRfc4122()) || str_contains($rows, $id->toBase32())));
        sort($tables);

        return array_values(array_diff($tables, $without));
    }
}
