<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use GardenManager\Identity\Tenancy\Application\Command\SyncOrganizationAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\SyncRoleAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\SyncTenantAccessCommandHandler;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AccessProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\AuthorizationStoreUnavailable;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\CellOperatorGrantedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\GroupCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\GroupDeletedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\GroupMemberAddedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\GroupMemberRemovedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\MembershipChangedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\MembershipCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\MembershipRevokedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OrganizationAdminGrantedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OrganizationAdminRevokedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OrganizationCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\RoleAssignmentCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\RoleAssignmentDeletedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\RoleChangedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\RoleCreatedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\RoleDeletedProjector;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\TenantCreatedProjector;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredCell;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The tuples that the commands of identity grant after their commit, and those that the projector of identity.events.v1
 * writes from the outbox when that write failed, against the OpenFGA of the test run and the test database.
 */
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(AccessProjector::class)]
#[CoversClass(OrganizationCreatedProjector::class)]
#[CoversClass(TenantCreatedProjector::class)]
#[CoversClass(MembershipCreatedProjector::class)]
#[CoversClass(MembershipChangedProjector::class)]
#[CoversClass(MembershipRevokedProjector::class)]
#[CoversClass(OrganizationAdminGrantedProjector::class)]
#[CoversClass(OrganizationAdminRevokedProjector::class)]
#[CoversClass(GroupCreatedProjector::class)]
#[CoversClass(GroupDeletedProjector::class)]
#[CoversClass(GroupMemberAddedProjector::class)]
#[CoversClass(GroupMemberRemovedProjector::class)]
#[CoversClass(RoleCreatedProjector::class)]
#[CoversClass(RoleChangedProjector::class)]
#[CoversClass(RoleDeletedProjector::class)]
#[CoversClass(RoleAssignmentCreatedProjector::class)]
#[CoversClass(RoleAssignmentDeletedProjector::class)]
#[CoversClass(SyncRoleAccessCommandHandler::class)]
#[CoversClass(SyncTenantAccessCommandHandler::class)]
#[CoversClass(SyncOrganizationAccessCommandHandler::class)]
final class AccessProjectionTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string UNREACHABLE = 'http://127.0.0.1:9';

    private ?string $apiUrl = null;

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->reachOpenFga();
        parent::tearDown();
    }

    public function testTheFounderOfATenantOwnsItOnceItIsProvisioned(): void
    {
        $client = self::createClient();
        [$token, $user] = self::user();
        self::startSession($client, $token);
        $organization = self::createOrganization($client, $token);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($organization['id'] ?? null);

        $tenant = self::createTenant($client, $token, $organization['id']);

        self::assertResponseStatusCodeSame(201, 'The creator of the organization is its admin at once.');
        self::assertIsString($tenant['id'] ?? null);
        $tenantObject = 'tenant:' . $tenant['id'];
        self::assertSame(self::grantsOf($tenant['id'], $organization['id'], $user), TupleReads::of(self::getContainer(), $tenantObject));
        self::assertSame([sprintf('organization:%s#admin@%s', $organization['id'], $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization['id']));

        $client->request('PATCH', '/v1/tenants/' . $tenant['id'], server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/merge-patch+json',
            'HTTP_IF_MATCH' => '"1"',
        ], content: '{"name":"South plots"}');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            ['check' => sprintf('%s#can_view_tenant@%s', $tenantObject, $user), 'consistency' => 'HIGHER_CONSISTENCY'],
            ['check' => sprintf('%s#can_manage_tenant@%s', $tenantObject, $user), 'consistency' => 'HIGHER_CONSISTENCY'],
        ], self::openFgaChecks(), 'The next checks of the creator read the datastore, which its own write changed.');
        self::assertSame([], CapturedLog::messages('warning'));
    }

    public function testASignUpGrantsTheAdminOfThePersonalOrganizationAndTheOwnerAndTheDefaultRolesOfItsTenant(): void
    {
        $client = self::createClient();
        [$token, $user] = self::user();
        self::startSession($client, $token);

        [$organization, $tenant] = $this->personalTenant($client, $token);

        self::assertSame([sprintf('organization:%s#admin@%s', $organization, $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization));
        self::assertSame(self::grantsOf($tenant, $organization, $user), TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        foreach (self::roleObjectsOf($tenant) as $role) {
            self::assertSame([sprintf('%s#tenant@tenant:%s', $role, $tenant)], TupleReads::of(self::getContainer(), $role));
        }
    }

    public function testAWriteThatFailsAfterTheCommitIsLoggedTheRequestSucceedsAndTheProjectorWritesIt(): void
    {
        $this->unreachOpenFga();
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);

        $organization = self::createOrganization($client, $token);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($organization['id'] ?? null);
        self::assertSame(
            ['The access that a command granted was not fully written to OpenFGA; the projector of identity writes it from the outbox.'],
            CapturedLog::messages('warning'),
        );
        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame([], TupleReads::of(self::getContainer(), 'organization:' . $organization['id']));

        self::assertSame([ProcessOutcome::Handled], array_map($this->consume(...), self::recordsOf($principalId)));

        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'admin', 'organization:' . $organization['id']));
    }

    public function testTheEventsOfANewTenantWriteWhatWasLostInOpenFga(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [$organization, $tenant] = $this->personalTenant($client, $token);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);
        $tuples = [...TupleReads::of(self::getContainer(), 'tenant:' . $tenant), ...array_merge(...array_map(static fn(string $role): array => TupleReads::of(self::getContainer(), $role), self::roleObjectsOf($tenant)))];
        $lost = array_map(static function (string $tuple): TupleKey {
            [$object, $grant] = explode('#', $tuple, 2) + ['', ''];
            [$relation, $subject] = explode('@', $grant, 2) + ['', ''];

            return new TupleKey($subject, $relation, $object);
        }, $tuples);
        $openFga->write(deletes: $lost);
        self::assertSame([], TupleReads::of(self::getContainer(), 'tenant:' . $tenant));

        self::assertSame(array_fill(0, 5, ProcessOutcome::Handled), array_map($this->consume(...), self::recordsOf($principalId)));

        self::assertSame(self::grantsOf($tenant, $organization, $user), TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        foreach (self::roleObjectsOf($tenant) as $role) {
            self::assertSame([sprintf('%s#tenant@tenant:%s', $role, $tenant)], TupleReads::of(self::getContainer(), $role));
        }
    }

    public function testAnEventConsumedAgainLeavesEachTupleOnceAndNoError(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [$organization, $tenant] = $this->personalTenant($client, $token);
        $records = self::recordsOf($principalId);
        $expected = self::grantsOf($tenant, $organization, $user);

        self::assertSame(array_fill(0, 5, ProcessOutcome::Handled), array_map($this->consume(...), $records));
        self::assertSame(array_fill(0, 5, ProcessOutcome::HeldByInbox), array_map($this->consume(...), $records));
        TenancyRows::forgetInbox(...array_map(self::eventId(...), $records));
        self::assertSame(array_fill(0, 5, ProcessOutcome::Handled), array_map($this->consume(...), $records));

        self::assertSame($expected, TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        self::assertSame([sprintf('organization:%s#admin@%s', $organization, $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization));
        self::assertSame([], CapturedLog::messages('warning'));
        self::assertSame([], CapturedLog::messages('error'));
    }

    public function testALateEventGrantsNothingThatTheRowsNoLongerGrant(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [$organization, $tenant] = $this->personalTenant($client, $token);
        TenancyRows::removeMembership(Ulid::fromString($tenant)->toRfc4122(), $principalId->toRfc4122());
        $membershipCreated = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, OutboxTenancyEvents::MEMBERSHIP_CREATED)));
        self::assertCount(1, $membershipCreated);

        self::assertSame(ProcessOutcome::Handled, $this->consume($membershipCreated[0]));

        self::assertSame(self::grantsOf($tenant, $organization), TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        self::assertFalse(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant));
        self::assertSame(
            [sprintf('The authorization tuples of tenant %s were repaired: 0 written and 1 deleted.', $tenant)],
            array_values(array_filter(CapturedLog::messages('info'), static fn(string $message): bool => str_starts_with($message, 'The authorization tuples of'))),
        );
    }

    public function testAnOpenFgaThatDoesNotAnswerIsATransientFailureThatClaimsNothing(): void
    {
        $client = self::createClient();
        [$token, , $principalId] = self::user();
        self::startSession($client, $token);
        $this->personalTenant($client, $token);
        $tenantCreated = self::lastRecordOf($principalId, OutboxTenancyEvents::TENANT_CREATED);
        $this->unreachOpenFga();
        self::ensureKernelShutdown();
        self::bootKernel();

        $failure = null;
        try {
            $this->consume($tenantCreated);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(AuthorizationStoreUnavailable::class, $failure);
        self::assertContains(TransientFailure::class, class_implements($failure));
        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame(ProcessOutcome::Handled, $this->consume($tenantCreated), 'The failed attempt left no claim in the inbox.');
    }

    public function testEachFactOfTheTenancyModuleHasItsProjector(): void
    {
        self::bootKernel();
        $handlers = self::getContainer()->get(EventHandlers::class);
        self::assertInstanceOf(EventHandlers::class, $handlers);

        self::assertInstanceOf(OrganizationCreatedProjector::class, $handlers->for(OutboxTenancyEvents::ORGANIZATION_CREATED));
        self::assertInstanceOf(TenantCreatedProjector::class, $handlers->for(OutboxTenancyEvents::TENANT_CREATED));
        self::assertInstanceOf(MembershipCreatedProjector::class, $handlers->for(OutboxTenancyEvents::MEMBERSHIP_CREATED));
        self::assertInstanceOf(MembershipChangedProjector::class, $handlers->for(OutboxTenancyEvents::MEMBERSHIP_CHANGED));
        self::assertInstanceOf(MembershipRevokedProjector::class, $handlers->for(OutboxTenancyEvents::MEMBERSHIP_REVOKED));
        self::assertInstanceOf(OrganizationAdminGrantedProjector::class, $handlers->for(OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED));
        self::assertInstanceOf(OrganizationAdminRevokedProjector::class, $handlers->for(OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED));
        self::assertInstanceOf(CellOperatorGrantedProjector::class, $handlers->for(OutboxTenancyEvents::CELL_OPERATOR_GRANTED));
        self::assertInstanceOf(RoleCreatedProjector::class, $handlers->for(OutboxTenancyEvents::ROLE_CREATED));
        self::assertInstanceOf(RoleChangedProjector::class, $handlers->for(OutboxTenancyEvents::ROLE_CHANGED));
        self::assertInstanceOf(RoleDeletedProjector::class, $handlers->for(OutboxTenancyEvents::ROLE_DELETED));
        self::assertInstanceOf(GroupCreatedProjector::class, $handlers->for(OutboxTenancyEvents::GROUP_CREATED));
        self::assertInstanceOf(GroupDeletedProjector::class, $handlers->for(OutboxTenancyEvents::GROUP_DELETED));
        self::assertInstanceOf(GroupMemberAddedProjector::class, $handlers->for(OutboxTenancyEvents::GROUP_MEMBER_ADDED));
        self::assertInstanceOf(GroupMemberRemovedProjector::class, $handlers->for(OutboxTenancyEvents::GROUP_MEMBER_REMOVED));
        self::assertInstanceOf(RoleAssignmentCreatedProjector::class, $handlers->for(OutboxTenancyEvents::ROLE_ASSIGNMENT_CREATED));
        self::assertInstanceOf(RoleAssignmentDeletedProjector::class, $handlers->for(OutboxTenancyEvents::ROLE_ASSIGNMENT_DELETED));
    }

    public function testTheEventsOfARoleMakeItsTuplesWhatItsRowGrants(): void
    {
        $client = self::createClient();
        [$token, , $principalId] = self::user();
        self::startSession($client, $token);
        [, $tenant] = $this->personalTenant($client, $token);
        $roles = sprintf('/v1/tenants/%s/roles', $tenant);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);

        $role = self::call($client, 'POST', $roles, $token, ['name' => 'Volunteers', 'permissions' => ['can_manage_members']]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($role['id'] ?? null);
        $object = sprintf('role:%s/%s', $tenant, $role['id']);
        $ofTenant = new TupleKey('tenant:' . $tenant, 'tenant', $object);
        $permission = static fn(string $relation): TupleKey => new TupleKey($object . '#assignee', $relation, 'tenant:' . $tenant);
        $openFga->write(deletes: [$ofTenant, $permission('can_manage_members')]);
        self::assertSame([[], []], [TupleReads::of(self::getContainer(), $object), self::grantsTo($tenant, $object)]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::ROLE_CREATED)));
        self::assertSame([[$ofTenant->toString()], [$permission('can_manage_members')->toString()]], [TupleReads::of(self::getContainer(), $object), self::grantsTo($tenant, $object)], 'The projector wrote what a failed write left missing.');

        self::patch($client, $roles . '/' . $role['id'], $token, ['permissions' => ['can_view_audit_log']]);
        self::assertResponseStatusCodeSame(200);
        $openFga->write([$permission('can_manage_members')], [$permission('can_view_audit_log')]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::ROLE_CHANGED)));
        self::assertSame([$permission('can_view_audit_log')->toString()], self::grantsTo($tenant, $object));

        self::call($client, 'DELETE', $roles . '/' . $role['id'], $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write([$ofTenant, $permission('can_view_audit_log'), new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'assignee', $object)]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::ROLE_DELETED)));
        self::assertSame([[], []], [TupleReads::of(self::getContainer(), $object), self::grantsTo($tenant, $object)], 'No tuple of a deleted role stays.');
    }

    public function testTheEventsOfAGroupMakeItsTuplesWhatItsRowsGrant(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [, $tenant] = $this->personalTenant($client, $token);
        $groups = sprintf('/v1/tenants/%s/groups', $tenant);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);

        $group = self::call($client, 'POST', $groups, $token, ['name' => 'Pruners']);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($group['id'] ?? null);
        $object = sprintf('group:%s/%s', $tenant, $group['id']);
        $ofTenant = new TupleKey('tenant:' . $tenant, 'tenant', $object);
        $member = new TupleKey($user, 'member', $object);
        $openFga->write(deletes: [$ofTenant]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::GROUP_CREATED)));
        self::assertSame([$ofTenant->toString()], TupleReads::of(self::getContainer(), $object), 'The projector wrote what a failed write left missing.');

        self::call($client, 'PUT', sprintf('%s/%s/members/%s', $groups, $group['id'], $principalId->toRfc4122()), $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write(deletes: [$member]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::GROUP_MEMBER_ADDED)));
        self::assertSame([$member->toString(), $ofTenant->toString()], TupleReads::of(self::getContainer(), $object));

        self::call($client, 'DELETE', sprintf('%s/%s/members/%s', $groups, $group['id'], $principalId->toRfc4122()), $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write([$member]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::GROUP_MEMBER_REMOVED)));
        self::assertSame([$ofTenant->toString()], TupleReads::of(self::getContainer(), $object), 'A grant that overtook the removal is deleted again.');

        self::call($client, 'DELETE', $groups . '/' . $group['id'], $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write([$ofTenant, $member]);
        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::GROUP_DELETED)));
        self::assertSame([], TupleReads::of(self::getContainer(), $object));
    }

    public function testTheRevocationOfAMembershipDeletesATupleThatALateGrantBroughtBack(): void
    {
        $client = self::createClient();
        [$token, , $principalId] = self::user();
        [, $member, $memberId] = self::user();
        self::startSession($client, $token);
        [, $tenant] = $this->personalTenant($client, $token);
        StoredTenants::addMember(self::getContainer(), Ulid::fromString($tenant), $memberId);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);

        self::call($client, 'DELETE', sprintf('/v1/tenants/%s/members/%s', $tenant, $memberId->toRfc4122()), $token);
        self::assertResponseStatusCodeSame(204);
        $before = TupleReads::of(self::getContainer(), 'tenant:' . $tenant);
        $openFga->write([new TupleKey($member, 'member', 'tenant:' . $tenant)]);
        self::assertTrue(TupleReads::holds(self::getContainer(), $member, 'can_view_tenant', 'tenant:' . $tenant));

        self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::MEMBERSHIP_REVOKED)));

        self::assertSame($before, TupleReads::of(self::getContainer(), 'tenant:' . $tenant));
        self::assertFalse(TupleReads::holds(self::getContainer(), $member, 'can_view_tenant', 'tenant:' . $tenant));
    }

    public function testTheEventOfAChangedMembershipMakesItsTuplesWhatItsRoleGrants(): void
    {
        $client = self::createClient();
        [$token, , $principalId] = self::user();
        [, $member, $memberId] = self::user();
        self::startSession($client, $token);
        [, $tenant] = $this->personalTenant($client, $token);
        StoredTenants::addMember(self::getContainer(), Ulid::fromString($tenant), $memberId);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);
        [$asOwner, $asMember] = [new TupleKey($member, 'owner', 'tenant:' . $tenant), new TupleKey($member, 'member', 'tenant:' . $tenant)];

        foreach (['PUT' => [$asOwner, $asMember], 'DELETE' => [$asMember, $asOwner]] as $method => [$granted, $other]) {
            self::call($client, $method, sprintf('/v1/tenants/%s/owners/%s', $tenant, $memberId->toRfc4122()), $token);
            self::assertResponseStatusCodeSame(204);
            $after = TupleReads::of(self::getContainer(), 'tenant:' . $tenant);
            self::assertSame([true, false], [in_array($granted->toString(), $after, true), in_array($other->toString(), $after, true)], $method);
            $openFga->write([$other], [$granted]);

            self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::MEMBERSHIP_CHANGED)));

            self::assertSame($after, TupleReads::of(self::getContainer(), 'tenant:' . $tenant), $method);
        }
    }

    public function testTheEventsOfAnAssignmentMakeTheAssigneesOfTheRoleWhatItsRowsGrant(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        self::startSession($client, $token);
        [, $tenant] = $this->personalTenant($client, $token);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);
        $role = self::call($client, 'POST', sprintf('/v1/tenants/%s/roles', $tenant), $token, ['name' => 'Volunteers']);
        $group = self::call($client, 'POST', sprintf('/v1/tenants/%s/groups', $tenant), $token, ['name' => 'Pruners']);
        self::assertIsString($role['id'] ?? null);
        self::assertIsString($group['id'] ?? null);
        $object = sprintf('role:%s/%s', $tenant, $role['id']);
        $ofTenant = sprintf('%s#tenant@tenant:%s', $object, $tenant);

        foreach ([['members/' . $principalId->toRfc4122(), $user], ['groups/' . $group['id'], sprintf('group:%s/%s#member', $tenant, $group['id'])]] as [$assignee, $subject]) {
            $path = sprintf('/v1/tenants/%s/roles/%s/%s', $tenant, $role['id'], $assignee);
            $tuple = new TupleKey($subject, 'assignee', $object);
            self::call($client, 'PUT', $path, $token);
            self::assertResponseStatusCodeSame(204);
            $openFga->write(deletes: [$tuple]);
            self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::ROLE_ASSIGNMENT_CREATED)));
            self::assertSame([$tuple->toString(), $ofTenant], TupleReads::of(self::getContainer(), $object), 'The projector wrote what a failed write left missing.');

            self::call($client, 'DELETE', $path, $token);
            self::assertResponseStatusCodeSame(204);
            $openFga->write([$tuple]);
            self::assertSame(ProcessOutcome::Handled, $this->consume(self::lastRecordOf($principalId, OutboxTenancyEvents::ROLE_ASSIGNMENT_DELETED)));
            self::assertSame([$ofTenant], TupleReads::of(self::getContainer(), $object), 'A tuple without a row is deleted.');
        }
    }

    public function testTheEventsOfAGrantedAndARevokedAdminMakeTheTuplesOfTheOrganizationWhatItsAdminsGrant(): void
    {
        $client = self::createClient();
        [$token, $user, $principalId] = self::user();
        [$otherToken, $other] = self::user();
        self::startSession($client, $token);
        self::startSession($client, $otherToken);
        [$organization] = $this->personalTenant($client, $token);
        $admin = sprintf('/v1/organizations/%s/admins/%s', $organization, substr($other, strlen('user:')));
        $tuple = new TupleKey($other, 'admin', 'organization:' . $organization);
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);

        self::call($client, 'PUT', $admin, $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write(deletes: [$tuple]);
        $granted = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED)));
        self::assertCount(1, $granted);
        self::assertSame(ProcessOutcome::Handled, $this->consume($granted[0]));
        self::assertTrue(TupleReads::holds(self::getContainer(), $other, 'admin', 'organization:' . $organization), 'The projector wrote the access that a failed write left missing.');

        self::call($client, 'DELETE', $admin, $token);
        self::assertResponseStatusCodeSame(204);
        $openFga->write([$tuple]);
        $revoked = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED)));
        self::assertCount(1, $revoked);
        self::assertSame(ProcessOutcome::Handled, $this->consume($revoked[0]));

        self::assertSame([sprintf('organization:%s#admin@%s', $organization, $user)], TupleReads::of(self::getContainer(), 'organization:' . $organization));
    }

    public function testTheEventOfTheOperatorOfTheCellMakesTheTuplesOfTheCellWhatItsBootstrapGrants(): void
    {
        self::bootKernel();
        $operator = Uuid::v5(Uuid::v4(), 'operator');
        StoredTenants::storeUser(self::getContainer(), $operator);
        $cell = StoredCell::redeemedBy(self::getContainer(), $operator);
        $object = 'cell:' . $cell->toRfc4122();
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);
        $openFga->write([new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'operator', $object)]);
        $event = json_encode([
            'specversion' => '1.0',
            'id' => new Ulid()->toBase32(),
            'source' => 'urn:gm:identity',
            'type' => OutboxTenancyEvents::CELL_OPERATOR_GRANTED,
            'subject' => new Ulid()->toRfc4122(),
            'actor' => 'user:' . $operator->toRfc4122(),
            'aggregateversion' => 1,
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'data' => ['cellId' => $cell->toRfc4122(), 'userId' => $operator->toRfc4122()],
        ], JSON_THROW_ON_ERROR);

        try {
            self::assertSame(ProcessOutcome::Handled, $this->consume(new Record('identity.events.v1', 0, 0, null, $event)));
        } finally {
            StoredCell::remove();
        }

        self::assertSame([sprintf('%s#operator@user:%s', $object, $operator->toRfc4122())], TupleReads::of(self::getContainer(), $object));
    }

    /**
     * @return array{string, string} the ids of the personal organization and its tenant
     */
    private function personalTenant(KernelBrowser $client, string $token): array
    {
        $organization = self::signUp($client, $token);
        self::assertIsString($organization['id'] ?? null);
        $tenants = TenancyRows::tenantsOf(Ulid::fromString($organization['id'])->toRfc4122());
        self::assertCount(1, $tenants);

        return [$organization['id'], Ulid::fromString($tenants[0]['tenant_id'])->toBase32()];
    }

    private function consume(Record $record): ProcessOutcome
    {
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $decoder = self::getContainer()->get(EventDecoder::class);
        $handlers = self::getContainer()->get(EventHandlers::class);
        $processor = self::getContainer()->get(EventProcessor::class);
        self::assertInstanceOf(EventDecoder::class, $decoder);
        self::assertInstanceOf(EventHandlers::class, $handlers);
        self::assertInstanceOf(EventProcessor::class, $processor);
        $event = $decoder->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $event);
        $handler = $handlers->for($event->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return $processor->process($event, $handler);
    }

    /**
     * The events of the outbox whose actor is the user, as the relay publishes them.
     *
     * @return list<Record>
     */
    private static function recordsOf(Uuid $principalId): array
    {
        $records = [];
        foreach (TenancyRows::eventsOf($principalId, 'identity.events.v1') as $offset => $event) {
            $records[] = new Record($event['topic'], 0, $offset, $event['aggregateid'], $event['payload'], ['traceparent' => $event['traceparent']]);
        }

        return $records;
    }

    private static function lastRecordOf(Uuid $principalId, string $type): Record
    {
        $records = array_values(array_filter(self::recordsOf($principalId), static fn(Record $record): bool => str_contains((string) $record->value, sprintf('"type":"%s"', $type))));

        return array_last($records) ?? self::fail(sprintf('The outbox holds no %s.', $type));
    }

    /**
     * The tuples of a new tenant, sorted, with the owner when one is left.
     *
     * @return list<string>
     */
    private static function grantsOf(string $tenant, string $organization, ?string $owner = null): array
    {
        [$administrator, $auditor] = self::roleObjectsOf($tenant);
        $grants = [
            sprintf('tenant:%s#organization@organization:%s', $tenant, $organization),
            ...(null === $owner ? [] : [sprintf('tenant:%s#owner@%s', $tenant, $owner)]),
            ...array_map(static fn(string $permission): string => sprintf('tenant:%s#%s@%s#assignee', $tenant, $permission, $administrator), ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log']),
            sprintf('tenant:%s#can_view_audit_log@%s#assignee', $tenant, $auditor),
        ];
        sort($grants);

        return $grants;
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the tuples of the tenant that name the assignees of the role
     */
    private static function grantsTo(string $tenant, string $role): array
    {
        return array_values(array_filter(TupleReads::of(self::getContainer(), 'tenant:' . $tenant), static fn(string $tuple): bool => str_ends_with($tuple, '@' . $role . '#assignee')));
    }

    /**
     * @return array{string, string} the administrator and the auditor of the tenant, as the model names them
     */
    private static function roleObjectsOf(string $tenant): array
    {
        $roles = TenancyRows::defaultRolesOf(Ulid::fromString($tenant));

        return [sprintf('role:%s/%s', $tenant, $roles['administrator']), sprintf('role:%s/%s', $tenant, $roles['auditor'])];
    }

    private static function eventId(Record $record): string
    {
        $event = json_decode((string) $record->value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertIsString($event['id'] ?? null);

        return Ulid::fromString($event['id'])->toRfc4122();
    }

    /**
     * @return array{string, string, Uuid} an access token of a new user with a verified email, the user as a tuple
     *                                     names it, and its principal id
     */
    private static function user(): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Jo Example', 'email' => 'jo@example.com', 'email_verified' => true]);
        $principalId = AuthorizationTuples::principalOf($token);

        return [$token, 'user:' . $principalId->toRfc4122(), $principalId];
    }

    private function unreachOpenFga(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl ??= $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = self::UNREACHABLE;
    }

    private function reachOpenFga(): void
    {
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
    }
}
