<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Authorization;

use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\ChangeGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\ChangeRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteAnyTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\DemoteOwnerCommand;
use GardenManager\Identity\Tenancy\Application\Command\GrantOrganizationAdminCommand;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\RecordTenantSwitchCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\RenameTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\ResendInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Command\ResumeTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\RevokeInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Command\RevokeOrganizationAdminCommand;
use GardenManager\Identity\Tenancy\Application\Command\SuspendTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommand;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromMemberCommand;
use GardenManager\Identity\Tenancy\Application\Query\GetCellTenantQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetGroupQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetInvitationQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetRoleQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetTenantMemberQuery;
use GardenManager\Identity\Tenancy\Application\Query\GetTenantQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupCandidatesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupMembersQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupRolesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupsQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListInvitationsQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleAssigneesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleGroupCandidatesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleMemberCandidatesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListRolesQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListTenantMembersQuery;
use GardenManager\Identity\Tenancy\Application\Query\ListTenantOwnersQuery;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\DeclaredPermissions;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The permission checks of identity against the OpenFGA of the test run, through its API and the probe of the
 * permission checker, which dispatches a command that requires can_manage_members and asks a query that requires
 * can_view_tenant twice, on the tenant of its URL.
 */
#[CoversClass(OpenFgaPermissionChecker::class)]
#[CoversClass(PermissionMiddleware::class)]
final class PermissionCheckTest extends WebTestCase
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
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
        parent::tearDown();
    }

    public function testATenantAdminManagesTheMembersAndAPlainMemberGetsAPermissionProblem(): void
    {
        $client = self::createClient();
        $owner = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $organizationAdmin = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $member = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($owner));
        $organization = new Ulid();
        AuthorizationTuples::tenantOf(self::getContainer(), $tenant, $organization);
        AuthorizationTuples::organizationAdmin(self::getContainer(), $organization, AuthorizationTuples::principalOf($organizationAdmin));
        AuthorizationTuples::member(self::getContainer(), $tenant, AuthorizationTuples::principalOf($member));

        foreach (['the owner' => $owner, 'an admin of its organization' => $organizationAdmin] as $who => $token) {
            $client->request('POST', self::members($tenant), server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

            self::assertSame(204, $client->getResponse()->getStatusCode(), $who);
            self::assertSame([self::gate($tenant, $token), self::manageMembers($tenant, $token)], self::openFgaChecks(), $who);
        }
        $problem = self::call($client, 'POST', self::members($tenant), $member);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('permission-denied', $problem['type'] ?? null);
        self::assertSame([self::gate($tenant, $member), self::manageMembers($tenant, $member)], self::openFgaChecks());
    }

    public function testTheSameCheckTwiceInARequestAsksOpenFgaOnceAndTheNextRequestOfTheWorkerAsksAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($token));
        $check = sprintf('tenant:%s#can_view_tenant@user:%s', $tenant, AuthorizationTuples::principalOf($token)->toRfc4122());

        self::assertSame(['name' => 'North plots'], self::call($client, 'GET', sprintf('/v1/tenants/%s/authorization-probe/tenant', $tenant), $token));
        self::assertSame(
            [['check' => $check, 'consistency' => 'HIGHER_CONSISTENCY']],
            self::openFgaChecks(),
            'The membership gate asked, in a tenant the principal had not checked in before, and both queries took its answer.',
        );

        self::assertSame(['name' => 'North plots'], self::call($client, 'GET', sprintf('/v1/tenants/%s/authorization-probe/tenant', $tenant), $token));
        self::assertSame([
            ['check' => $check, 'consistency' => 'HIGHER_CONSISTENCY'],
            ['check' => $check, 'consistency' => 'MINIMIZE_LATENCY'],
        ], self::openFgaChecks(), 'The worker asks again in its next request, in the tenant of its last check.');
    }

    public function testWithOpenFgaUnreachableEveryMessageThatRequiresAPermissionIsDeniedWithAnErrorLog(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl = $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = self::UNREACHABLE;
        $client = self::createClient();
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($client, $token);
        $tenant = StoredTenants::create(self::getContainer());
        $organization = self::call($client, 'POST', '/v1/organizations', $token, ['name' => 'Riverside Allotments']);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($organization['id'] ?? null);
        CapturedLog::clear();

        $role = sprintf('/v1/tenants/%s/roles/%s', $tenant, new Ulid());
        $groups = sprintf('/v1/tenants/%s/groups', $tenant);
        $group = $groups . '/' . new Ulid();
        $member = sprintf('%s/members/%s', $group, Uuid::v4()->toRfc4122());
        $tenantMembers = sprintf('/v1/tenants/%s/members', $tenant);
        $owner = sprintf('/v1/tenants/%s/owners/%s', $tenant, Uuid::v4()->toRfc4122());
        $invitations = sprintf('/v1/tenants/%s/invitations', $tenant);
        $invitation = sprintf('%s/%s', $invitations, new Ulid());
        $requests = [
            AddGroupMemberCommand::class => fn(): array => self::call($client, 'PUT', $member, $token),
            AssignRoleToGroupCommand::class => fn(): array => self::call($client, 'PUT', $role . '/groups/' . new Ulid(), $token),
            AssignRoleToMemberCommand::class => fn(): array => self::call($client, 'PUT', $role . '/members/' . Uuid::v4()->toRfc4122(), $token),
            ChangeGroupCommand::class => fn(): array => self::patch($client, $group, $token, ['name' => 'Pruners']),
            ChangeRoleCommand::class => fn(): array => self::patch($client, $role, $token, ['name' => 'Volunteers']),
            CreateGroupCommand::class => fn(): array => self::call($client, 'POST', $groups, $token, ['name' => 'Pruners']),
            CreateInvitationCommand::class => fn(): array => self::call($client, 'POST', $invitations, $token, ['email' => 'sam@example.com']),
            CreateRoleCommand::class => fn(): array => self::call($client, 'POST', sprintf('/v1/tenants/%s/roles', $tenant), $token, ['name' => 'Volunteers']),
            CreateTenantCommand::class => fn(): array => self::call($client, 'POST', sprintf('/v1/organizations/%s/tenants', $organization['id']), $token, ['name' => 'North plots']),
            DeleteAnyTenantCommand::class => fn(): array => self::call($client, 'PUT', sprintf('/v1/cell/tenants/%s/deletion', $tenant), $token, ['name' => 'North plots']),
            DeleteGroupCommand::class => fn(): array => self::call($client, 'DELETE', $group, $token),
            DeleteRoleCommand::class => fn(): array => self::call($client, 'DELETE', $role, $token),
            DeleteTenantCommand::class => fn(): array => self::call($client, 'PUT', sprintf('/v1/organizations/%s/tenants/%s/deletion', $organization['id'], $tenant), $token, ['name' => 'North plots']),
            DemoteOwnerCommand::class => fn(): array => self::call($client, 'DELETE', $owner, $token),
            GrantOrganizationAdminCommand::class => fn(): array => self::call($client, 'PUT', self::admin($organization['id']), $token),
            PromoteMemberCommand::class => fn(): array => self::call($client, 'PUT', $owner, $token),
            RecordTenantSwitchCommand::class => fn(): array => self::call($client, 'POST', sprintf('/v1/tenants/%s/me/session', $tenant), $token),
            RemoveGroupMemberCommand::class => fn(): array => self::call($client, 'DELETE', $member, $token),
            RemoveMemberCommand::class => fn(): array => self::call($client, 'DELETE', $tenantMembers . '/' . Uuid::v4()->toRfc4122(), $token),
            RenameTenantCommand::class => fn(): array => self::patch($client, '/v1/tenants/' . $tenant, $token, ['name' => 'South plots']),
            ResendInvitationCommand::class => fn(): array => self::call($client, 'POST', $invitation . '/resend', $token),
            ResumeTenantCommand::class => fn(): array => self::call($client, 'DELETE', sprintf('/v1/cell/tenants/%s/suspension', $tenant), $token),
            RevokeInvitationCommand::class => fn(): array => self::call($client, 'POST', $invitation . '/revoke', $token),
            RevokeOrganizationAdminCommand::class => fn(): array => self::call($client, 'DELETE', self::admin($organization['id']), $token),
            SuspendTenantCommand::class => fn(): array => self::call($client, 'PUT', sprintf('/v1/cell/tenants/%s/suspension', $tenant), $token),
            TransferOwnershipCommand::class => fn(): array => self::call($client, 'POST', sprintf('/v1/tenants/%s/transfer-ownership', $tenant), $token, ['fromUserId' => Uuid::v4()->toRfc4122(), 'toUserId' => Uuid::v4()->toRfc4122()]),
            UnassignRoleFromGroupCommand::class => fn(): array => self::call($client, 'DELETE', $role . '/groups/' . new Ulid(), $token),
            UnassignRoleFromMemberCommand::class => fn(): array => self::call($client, 'DELETE', $role . '/members/' . Uuid::v4()->toRfc4122(), $token),
            GetCellTenantQuery::class => fn(): array => self::call($client, 'GET', sprintf('/v1/cell/tenants/%s', $tenant), $token),
            GetGroupQuery::class => fn(): array => self::call($client, 'GET', $group, $token),
            GetInvitationQuery::class => fn(): array => self::call($client, 'GET', $invitation, $token),
            GetRoleQuery::class => fn(): array => self::call($client, 'GET', $role, $token),
            GetTenantMemberQuery::class => fn(): array => self::call($client, 'GET', $tenantMembers . '/' . Uuid::v4()->toRfc4122(), $token),
            GetTenantQuery::class => fn(): array => self::call($client, 'GET', sprintf('/v1/tenants/%s/authorization-probe/tenant', $tenant), $token),
            ListGroupCandidatesQuery::class => fn(): array => self::call($client, 'GET', $tenantMembers . '?notInGroup=' . new Ulid(), $token),
            ListGroupMembersQuery::class => fn(): array => self::call($client, 'GET', $group . '/members', $token),
            ListGroupRolesQuery::class => fn(): array => self::call($client, 'GET', $group . '/roles', $token),
            ListGroupsQuery::class => fn(): array => self::call($client, 'GET', $groups, $token),
            ListInvitationsQuery::class => fn(): array => self::call($client, 'GET', $invitations, $token),
            ListRoleAssigneesQuery::class => fn(): array => self::call($client, 'GET', $role . '/assignees', $token),
            ListRoleGroupCandidatesQuery::class => fn(): array => self::call($client, 'GET', $groups . '?withoutRole=' . new Ulid(), $token),
            ListRoleMemberCandidatesQuery::class => fn(): array => self::call($client, 'GET', $tenantMembers . '?withoutRole=' . new Ulid(), $token),
            ListRolesQuery::class => fn(): array => self::call($client, 'GET', sprintf('/v1/tenants/%s/roles', $tenant), $token),
            ListTenantMembersQuery::class => fn(): array => self::call($client, 'GET', $tenantMembers, $token),
            ListTenantOwnersQuery::class => fn(): array => self::call($client, 'GET', sprintf('/v1/tenants/%s/owners', $tenant), $token),
        ];
        self::assertSame(DeclaredPermissions::messages(), array_keys($requests), 'Every message of identity that requires a permission is requested.');
        $requests['the probe of can_manage_members'] = fn(): array => self::call($client, 'POST', self::members($tenant), $token);
        foreach ($requests as $message => $request) {
            $problem = $request();

            self::assertIsArray($problem);
            self::assertSame(503, $client->getResponse()->getStatusCode(), $message);
            self::assertSame('service-unavailable', $problem['type'] ?? null, $message);
        }

        $errors = CapturedLog::messages('error');
        self::assertCount(count($requests), $errors);
        foreach ($errors as $error) {
            self::assertStringStartsWith('OpenFGA did not answer whether user:', $error);
        }
        self::assertSame([], TenancyRows::tenantsOf(Ulid::fromString($organization['id'])->toRfc4122()));
    }

    private static function members(Ulid $tenant): string
    {
        return sprintf('/v1/tenants/%s/authorization-probe/members', $tenant);
    }

    private static function admin(string $organizationId): string
    {
        return sprintf('/v1/organizations/%s/admins/%s', $organizationId, Uuid::v4()->toRfc4122());
    }

    /**
     * @return array{check: string, consistency: string}
     */
    private static function gate(Ulid $tenant, string $token): array
    {
        return [
            'check' => sprintf('tenant:%s#can_view_tenant@user:%s', $tenant, AuthorizationTuples::principalOf($token)->toRfc4122()),
            'consistency' => 'HIGHER_CONSISTENCY',
        ];
    }

    /**
     * @return array{check: string, consistency: string}
     */
    private static function manageMembers(Ulid $tenant, string $token): array
    {
        return [
            'check' => sprintf('tenant:%s#can_manage_members@user:%s', $tenant, AuthorizationTuples::principalOf($token)->toRfc4122()),
            'consistency' => 'HIGHER_CONSISTENCY',
        ];
    }
}
