<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\EffectivePermissions;
use GardenManager\Identity\Tenancy\Application\Query\GetTenantMemberQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListGroupRolesQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleAssigneesQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleGroupCandidatesQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListRoleMemberCandidatesQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListRolesQueryHandler;
use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\AssignRoleToGroupProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\AssignRoleToMemberProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GroupRolesProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MemberProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RoleAssigneesProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\UnassignRoleFromGroupProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\UnassignRoleFromMemberProcessor;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The roles of a tenant assigned to its members and groups through the API, with their rows in identity_test, their
 * tuples in the OpenFGA of the test run and the permissions that it then answers.
 */
#[CoversClass(AssignRoleToMemberCommandHandler::class)]
#[CoversClass(AssignRoleToGroupCommandHandler::class)]
#[CoversClass(UnassignRoleFromMemberCommandHandler::class)]
#[CoversClass(UnassignRoleFromGroupCommandHandler::class)]
#[CoversClass(AssignRoleToMemberProcessor::class)]
#[CoversClass(AssignRoleToGroupProcessor::class)]
#[CoversClass(UnassignRoleFromMemberProcessor::class)]
#[CoversClass(UnassignRoleFromGroupProcessor::class)]
#[CoversClass(ListRoleAssigneesQueryHandler::class)]
#[CoversClass(ListGroupRolesQueryHandler::class)]
#[CoversClass(ListRoleMemberCandidatesQueryHandler::class)]
#[CoversClass(ListRoleGroupCandidatesQueryHandler::class)]
#[CoversClass(ListRolesQueryHandler::class)]
#[CoversClass(GetTenantMemberQueryHandler::class)]
#[CoversClass(RoleAssigneesProvider::class)]
#[CoversClass(GroupRolesProvider::class)]
#[CoversClass(MemberProvider::class)]
#[CoversClass(EffectivePermissions::class)]
final class RoleAssignmentApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $token;
    private Uuid $owner;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Jo Fields', 'email' => 'jo@example.com', 'email_verified' => true]);
        $this->owner = AuthorizationTuples::principalOf($this->token);
        self::startSession($this->client, $this->token);
        $this->tenant = $this->newTenant();
    }

    public function testARoleAssignedToAGroupGivesEveryMemberOfItItsPermissionsAndTakesThemBackWithIt(): void
    {
        $role = $this->role('Log readers', RolePermission::ViewAuditLog);
        [$sam, $samId] = $this->member('Sam Moss');
        [$kim, $kimId] = $this->member();
        [$lee] = $this->member();
        $group = $this->group('Pruners', $samId, $kimId);

        $this->assign($role, $group);

        self::assertContains(sprintf('%s#assignee@group:%s/%s#member', $this->object($role), $this->tenant, $group), $this->tuples($role));
        foreach ([$samId, $kimId] as $member) {
            self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $member->toRfc4122(), 'can_view_audit_log', 'tenant:' . $this->tenant));
        }
        self::assertSame([['can_view_tenant', 'can_view_audit_log'], ['can_view_tenant', 'can_view_audit_log'], ['can_view_tenant']], array_map($this->permissionsOf(...), [$sam, $kim, $lee]));

        self::call($this->client, 'DELETE', $this->assignee($role, $group), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], TenancyRows::assigneesOf($role));
        foreach ([$samId, $kimId] as $member) {
            self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $member->toRfc4122(), 'can_view_audit_log', 'tenant:' . $this->tenant));
        }
    }

    public function testARoleIsAssignedToAMemberListedAndTakenBackAndKeepsItsVersion(): void
    {
        $role = $this->role('Greeters', RolePermission::ManageMembers);
        [$sam, $samId] = $this->member('Sam Moss', 'sam@example.com');
        [, $kimId] = $this->member();
        $group = $this->group('Pruners');

        foreach ([$samId, $group, $kimId, $samId] as $assignee) {
            $this->assign($role, $assignee);
        }

        self::assertSame(['can_view_tenant', 'can_view_members', 'can_manage_members'], $this->permissionsOf($sam));
        self::assertSame([
            'items' => [
                ['userId' => $samId->toRfc4122(), 'groupId' => null, 'name' => 'Sam Moss', 'email' => 'sam@example.com'],
                ['userId' => null, 'groupId' => (string) $group, 'name' => 'Pruners', 'email' => null],
                ['userId' => $kimId->toRfc4122(), 'groupId' => null, 'name' => null, 'email' => null],
            ],
            'memberCount' => 2,
            'groupCount' => 1,
            'next' => null,
            'previous' => null,
        ], self::call($this->client, 'GET', $this->roles($role) . '/assignees', $this->token));
        self::assertSame(['roles' => [['id' => (string) $role, 'name' => 'Greeters', 'defaultRole' => null]]], self::call($this->client, 'GET', $this->groupsUri($group) . '/roles', $this->token));
        self::call($this->client, 'GET', $this->roles($role), $this->token);
        self::assertResponseHeaderSame('ETag', '"1"', 'An assignment does not refuse a change of the role.');

        self::call($this->client, 'DELETE', $this->assignee($role, $samId), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([(string) $group, $kimId->toRfc4122()], TenancyRows::assigneesOf($role));
        self::assertSame(['can_view_tenant'], $this->permissionsOf($sam), 'The member loses it at the next request.');

        foreach ([$samId, $this->group('Waterers')] as $stranger) {
            $problem = self::call($this->client, 'DELETE', $this->assignee($role, $stranger), $this->token);
            self::assertResponseStatusCodeSame(404);
            self::assertSame('role-assignment-not-found', $problem['type'] ?? null);
        }
    }

    public function testAssigningARoleAgainChangesNoRowAndWritesAMissingTupleAgain(): void
    {
        $role = $this->role('Greeters', RolePermission::ManageMembers);
        [, $samId] = $this->member();
        $this->assign($role, $samId);
        $tuples = $this->tuples($role);
        $events = count(TenancyRows::eventsOf($this->owner));
        $tuple = new TupleKey('user:' . $samId->toRfc4122(), 'assignee', $this->object($role));
        self::assertContains($tuple->toString(), $tuples);
        $this->openFga()->write(deletes: [$tuple]);

        $this->assign($role, $samId);

        self::assertSame($tuples, $this->tuples($role));
        self::assertCount($events, TenancyRows::eventsOf($this->owner));
        self::assertSame([$samId->toRfc4122()], TenancyRows::assigneesOf($role));
    }

    public function testTheEffectivePermissionsOfAMemberAreWhatOpenFgaAnswers(): void
    {
        $auditor = Ulid::fromString(TenancyRows::defaultRolesOf($this->tenant)['auditor']);
        $administrator = Ulid::fromString(TenancyRows::defaultRolesOf($this->tenant)['administrator']);
        $planner = $this->role('Planners', RolePermission::ManageGroups, RolePermission::ViewAuditLog);
        $idle = $this->role('Nothing yet');
        [$direct, $directId] = $this->member('Dee Direct', 'dee@example.com');
        [$grouped, $groupedId] = $this->member();
        [$both, $bothId] = $this->member();
        [$plain, $plainId] = $this->member();
        $pruners = $this->group('Pruners', $groupedId, $bothId);
        $board = $this->group('Board', $bothId);
        foreach ([[$planner, $directId], [$idle, $directId], [$auditor, $pruners], [$planner, $bothId], [$administrator, $board]] as [$role, $assignee]) {
            $this->assign($role, $assignee);
        }
        [$organizationAdmin, $organizationAdminId] = $this->member();
        self::call($this->client, 'PUT', sprintf('/v1/organizations/%s/admins/%s', $this->organization(), $organizationAdminId->toRfc4122()), $this->token);
        self::assertResponseStatusCodeSame(204);

        $shown = [];
        $sources = [];
        foreach ([[$direct, $directId], [$grouped, $groupedId], [$both, $bothId], [$plain, $plainId], [$organizationAdmin, $organizationAdminId], [$this->token, $this->owner]] as [$token, $id]) {
            $member = self::call($this->client, 'GET', $this->members($id), $this->token);
            self::assertResponseStatusCodeSame(200);
            self::assertIsArray($member['permissions'] ?? null);
            self::assertSame($this->permissionsOf($token), array_column($member['permissions'], 'permission'));
            $shown[] = $member;
            $sources[] = array_column($member['permissions'], 'sources', 'permission');
        }

        $role = static fn(Ulid $id, ?string $name, ?string $default = null): array => ['id' => (string) $id, 'name' => $name, 'defaultRole' => $default];
        $asPlanner = ['type' => 'role', 'role' => $role($planner, 'Planners'), 'group' => null];
        self::assertSame([
            'userId' => $directId->toRfc4122(),
            'displayName' => 'Dee Direct',
            'email' => 'dee@example.com',
            'role' => 'member',
            'groups' => [],
            'roles' => [['role' => $role($planner, 'Planners'), 'group' => null], ['role' => $role($idle, 'Nothing yet'), 'group' => null]],
            'permissions' => [
                ['permission' => 'can_view_tenant', 'sources' => [['type' => 'member', 'role' => null, 'group' => null]]],
                ['permission' => 'can_view_members', 'sources' => [$asPlanner]],
                ['permission' => 'can_manage_groups', 'sources' => [$asPlanner]],
                ['permission' => 'can_view_audit_log', 'sources' => [$asPlanner]],
            ],
        ], $shown[0]);
        self::assertEqualsCanonicalizing([['id' => (string) $pruners, 'name' => 'Pruners'], ['id' => (string) $board, 'name' => 'Board']], $shown[2]['groups'] ?? null);
        self::assertSame(
            [
                ['type' => 'role', 'role' => $role($auditor, null, 'auditor'), 'group' => ['id' => (string) $pruners, 'name' => 'Pruners']],
                $asPlanner,
                ['type' => 'role', 'role' => $role($administrator, null, 'administrator'), 'group' => ['id' => (string) $board, 'name' => 'Board']],
            ],
            $sources[2]['can_view_audit_log'] ?? null,
        );
        self::assertSame([['type' => 'organization-admin', 'role' => null, 'group' => null]], $sources[4]['can_manage_tenant'] ?? null);
        self::assertSame([['type' => 'owner', 'role' => null, 'group' => null], ['type' => 'organization-admin', 'role' => null, 'group' => null]], $sources[5]['can_view_tenant'] ?? null);
    }

    public function testWhoChangesTheirOwnRolesSeesItAtTheNextRequest(): void
    {
        $administrator = Ulid::fromString(TenancyRows::defaultRolesOf($this->tenant)['administrator']);
        [$sam, $samId] = $this->member();
        $group = $this->group('Board', $samId);
        $everything = array_values(array_diff(TenantPermissionCatalog::PERMISSIONS, ['can_manage_tenant', 'can_delete_tenant']));
        $this->assign($administrator, $samId);
        self::assertSame($everything, $this->permissionsOf($sam));

        $this->assign($administrator, $group, $sam);
        self::call($this->client, 'DELETE', $this->assignee($administrator, $samId), $sam);
        self::assertResponseStatusCodeSame(204);
        self::assertSame($everything, $this->permissionsOf($sam), 'The group still gives them.');

        self::call($this->client, 'DELETE', $this->assignee($administrator, $group), $sam);
        self::assertResponseStatusCodeSame(204, 'The last administrator may take the role from themselves.');
        self::assertSame(['can_view_tenant'], $this->permissionsOf($sam), 'The tuple of a group names no user, and its member sees the change at once.');
        self::call($this->client, 'PUT', $this->assignee($administrator, $samId), $sam);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheCandidatesOfAnAssignmentAreThoseThatDoNotHaveItYet(): void
    {
        $greeters = $this->role('Greeters');
        $readers = $this->role('Readers');
        [, $samId] = $this->member();
        [, $kimId] = $this->member();
        [$pruners, $waterers] = [$this->group('Pruners', $kimId), $this->group('Waterers')];
        $this->assign($greeters, $samId);
        $this->assign($greeters, $pruners);
        $ids = function (string $uri, string $key = 'id'): array {
            $page = self::call($this->client, 'GET', $uri, $this->token);
            self::assertResponseStatusCodeSame(200);
            self::assertIsArray($page['items'] ?? null);

            return array_column($page['items'], $key);
        };

        self::assertSame([$this->owner->toRfc4122(), $kimId->toRfc4122()], $ids($this->members() . '?withoutRole=' . $greeters, 'userId'), 'Who has the role through a group may get it directly.');
        self::assertSame([(string) $waterers], $ids($this->groupsUri() . '?withoutRole=' . $greeters));
        self::assertSame([(string) $pruners, (string) $waterers], $ids($this->groupsUri() . '?withoutRole=' . $readers));
        self::assertCount(3, $ids($this->roles() . '?unassignedToMember=' . $samId->toRfc4122()));
        self::assertNotContains((string) $greeters, $ids($this->roles() . '?unassignedToMember=' . $samId->toRfc4122()));
        self::assertNotContains((string) $greeters, $ids($this->roles() . '?unassignedToGroup=' . $pruners));
        self::assertContains((string) $greeters, $ids($this->roles() . '?unassignedToGroup=' . $waterers));
    }

    public function testAFilterOfTheCandidatesThatNamesNothingOfTheTenantIsAProblem(): void
    {
        $role = $this->role('Greeters');
        $group = $this->group('Pruners');
        foreach ([
            [$this->members() . '?withoutRole=' . new Ulid(), 404, 'role-not-found'],
            [$this->members() . '?withoutRole=greeters', 422, 'validation-failed'],
            [$this->members() . '?withoutRole=' . $role . '&notInGroup=' . $group, 400, 'bad-request'],
            [$this->groupsUri() . '?withoutRole=' . new Ulid(), 404, 'role-not-found'],
            [$this->groupsUri() . '?withoutRole=', 422, 'validation-failed'],
            [$this->roles() . '?unassignedToMember=' . Uuid::v4()->toRfc4122(), 404, 'membership-not-found'],
            [$this->roles() . '?unassignedToMember=sam', 422, 'validation-failed'],
            [$this->roles() . '?unassignedToGroup=' . new Ulid(), 404, 'group-not-found'],
            [$this->roles() . '?unassignedToGroup=pruners', 422, 'validation-failed'],
            [$this->roles(new Ulid()) . '/assignees', 404, 'role-not-found'],
            [$this->roles($role) . '/assignees?cursor=nonsense', 400, 'cursor-invalid'],
            [$this->groupsUri(new Ulid()) . '/roles', 404, 'group-not-found'],
            [$this->members(Uuid::v4()), 404, 'membership-not-found'],
        ] as [$uri, $status, $type]) {
            $problem = self::call($this->client, 'GET', $uri, $this->token);
            self::assertSame([$uri, $status, $type], [$uri, $this->client->getResponse()->getStatusCode(), $problem['type'] ?? null]);
        }
    }

    public function testARoleAMemberAndAGroupOfAnotherTenantAreNotFound(): void
    {
        $role = $this->role('Greeters', RolePermission::ManageMembers);
        [, $samId] = $this->member();
        $group = $this->group('Pruners');
        $first = $this->tenant;
        $this->tenant = $this->newTenant();
        $theirRole = $this->role('Greeters', RolePermission::ManageMembers);
        [, $theirMember] = $this->member();
        $theirGroup = $this->group('Pruners');
        $this->tenant = $first;

        foreach ([[$role, $theirMember, 'membership-not-found'], [$role, $theirGroup, 'group-not-found'], [$theirRole, $samId, 'role-not-found'], [$theirRole, $group, 'role-not-found']] as [$assigned, $assignee, $type]) {
            $problem = self::call($this->client, 'PUT', $this->assignee($assigned, $assignee), $this->token);
            self::assertResponseStatusCodeSame(404);
            self::assertSame($type, $problem['type'] ?? null);
        }
        foreach ([$samId, $group] as $assignee) {
            self::assertSame('role-not-found', self::call($this->client, 'DELETE', $this->assignee($theirRole, $assignee), $this->token)['type'] ?? null);
        }
        self::assertSame([[], []], [TenancyRows::assigneesOf($role), TenancyRows::assigneesOf($theirRole)]);
        self::assertSame([sprintf('%s#tenant@tenant:%s', $this->object($role), $this->tenant)], $this->tuples($role));
    }

    public function testOnlyWhoManagesTheRolesAssignsThemAndOnlyWhoSeesTheMembersSeesTheirPermissions(): void
    {
        $role = $this->role('Greeters');
        [$plain, $plainId] = $this->member();
        [$groupManager, $groupManagerId] = $this->member();
        $group = $this->group('Pruners');
        $this->assign($this->role('Group managers', RolePermission::ManageGroups), $groupManagerId);

        foreach ([$plain, $groupManager] as $token) {
            foreach (['PUT', 'DELETE'] as $method) {
                foreach ([$plainId, $group] as $assignee) {
                    $this->assertDenied($method, $this->assignee($role, $assignee), $token);
                }
            }
            foreach ([$this->roles($role) . '/assignees', $this->members() . '?withoutRole=' . $role, $this->groupsUri() . '?withoutRole=' . $role] as $uri) {
                $this->assertDenied('GET', $uri, $token);
            }
        }
        self::assertSame([], TenancyRows::assigneesOf($role));
        $this->assertDenied('GET', $this->members($plainId), $plain);
        $this->assertDenied('GET', $this->groupsUri($group) . '/roles', $plain);
        self::call($this->client, 'GET', $this->members($plainId), $groupManager);
        self::assertResponseStatusCodeSame(200);
        self::call($this->client, 'GET', $this->groupsUri($group) . '/roles', $groupManager);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAGroupThatHoldsARoleIsDeletedOnlyWithAConfirmationAndItsAssignmentGoes(): void
    {
        $role = $this->role('Greeters', RolePermission::ManageMembers);
        $group = $this->group('Pruners');
        $this->assign($role, $group);

        $problem = self::call($this->client, 'DELETE', $this->groupsUri($group), $this->token);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['group-in-use', sprintf('Group %s has 0 member(s) and holds 1 role(s); confirm=true deletes it with its memberships and the assignments of its roles.', $group)], [$problem['type'] ?? null, $problem['detail'] ?? null]);

        self::call($this->client, 'DELETE', $this->groupsUri($group) . '?confirm=true', $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], TenancyRows::assigneesOf($role));
        self::assertSame([sprintf('%s#tenant@tenant:%s', $this->object($role), $this->tenant)], $this->tuples($role));
    }

    public function testADeletedRoleTakesItsAssignmentsAlong(): void
    {
        $role = $this->role('Greeters', RolePermission::ManageMembers);
        [$sam, $samId] = $this->member();
        [, $kimId] = $this->member();
        $group = $this->group('Pruners', $kimId);
        $this->assign($role, $samId);
        $this->assign($role, $group);

        self::assertSame('role-in-use', self::call($this->client, 'DELETE', $this->roles($role), $this->token)['type'] ?? null);
        self::assertResponseStatusCodeSame(409);
        self::call($this->client, 'DELETE', $this->roles($role) . '?confirm=true', $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([[], []], [TenancyRows::assigneesOf($role), $this->tuples($role)]);
        self::assertSame(['can_view_tenant'], $this->permissionsOf($sam));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $kimId->toRfc4122(), 'can_manage_members', 'tenant:' . $this->tenant));
        $revoked = array_filter(TenancyRows::eventsOf($this->owner, 'audit.events.v1'), fn(array $event): bool => str_contains(stripslashes($event['payload']), sprintf('"change":"revoke","subject":"%s"', 'user:' . $samId->toRfc4122())) || str_contains(stripslashes($event['payload']), sprintf('"change":"revoke","subject":"group:%s/%s#member"', $this->tenant, $group)));
        self::assertCount(2, $revoked, 'Each assignment is a revocation of its own.');
    }

    public function testAFullRoleTakesNoOtherAssigneeAndIsDeletedWithAllOfThem(): void
    {
        $role = $this->role('Greeters');
        [, $samId] = $this->member();
        $group = $this->group('Pruners');
        TenancyRows::assignToNewGroups($this->tenant, $role, RoleAssignment::MAX_PER_ROLE - 1);
        $this->assign($role, $samId);

        $problem = self::call($this->client, 'PUT', $this->assignee($role, $group), $this->token);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('role-full', $problem['type'] ?? null);
        $this->assign($role, $samId);
        $page = self::call($this->client, 'GET', $this->roles($role) . '/assignees', $this->token);
        self::assertIsArray($page['items'] ?? null);
        self::assertSame([ListRoleAssigneesQueryHandler::PAGE_SIZE, 1, RoleAssignment::MAX_PER_ROLE - 1], [count($page['items']), $page['memberCount'] ?? null, $page['groupCount'] ?? null]);
        self::assertIsString($page['next'] ?? null);
        $next = self::call($this->client, 'GET', $this->roles($role) . '/assignees?cursor=' . $page['next'], $this->token);
        self::assertIsString($next['previous'] ?? null);
        self::assertSame($page['items'], self::call($this->client, 'GET', $this->roles($role) . '/assignees?cursor=' . $next['previous'], $this->token)['items'] ?? null);

        self::call($this->client, 'DELETE', $this->roles($role) . '?confirm=true', $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], TenancyRows::assigneesOf($role));
    }

    private function assertDenied(string $method, string $uri, string $token): void
    {
        $problem = self::call($this->client, $method, $uri, $token);
        self::assertSame([$method, $uri, 403, 'permission-denied'], [$method, $uri, $this->client->getResponse()->getStatusCode(), $problem['type'] ?? null]);
    }

    private function assign(Ulid $role, Uuid|Ulid $assignee, ?string $token = null): void
    {
        self::call($this->client, 'PUT', $this->assignee($role, $assignee), $token ?? $this->token);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * @return list<string> the permissions of the tenant that OpenFGA answers the user of the token
     */
    private function permissionsOf(string $token): array
    {
        $permissions = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/me/permissions', $this->tenant), $token)['permissions'] ?? null;
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($permissions);

        return array_map(static fn(mixed $permission): string => is_string($permission) ? $permission : self::fail('A permission is no text.'), array_values($permissions));
    }

    private function role(string $name, RolePermission ...$permissions): Ulid
    {
        $role = self::call($this->client, 'POST', $this->roles(), $this->token, ['name' => $name, 'permissions' => array_column($permissions, 'value')]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($role['id'] ?? null);

        return Ulid::fromString($role['id']);
    }

    private function group(string $name, Uuid ...$members): Ulid
    {
        $group = self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => $name]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($group['id'] ?? null);
        foreach ($members as $member) {
            self::call($this->client, 'PUT', sprintf('%s/%s/members/%s', $this->groupsUri(), $group['id'], $member->toRfc4122()), $this->token);
            self::assertResponseStatusCodeSame(204);
        }

        return Ulid::fromString($group['id']);
    }

    /**
     * @return array{string, Uuid} the access token and the principal id of a new member of the tenant
     */
    private function member(?string $name = null, ?string $email = null): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), array_filter(['name' => $name, 'email' => $email], is_string(...)));
        $principal = AuthorizationTuples::principalOf($token);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $principal);
        self::startSession($this->client, $token);

        return [$token, $principal];
    }

    private function newTenant(): Ulid
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);

        return Ulid::fromString($tenant['id']);
    }

    private function organization(): string
    {
        $organization = self::call($this->client, 'GET', '/v1/tenants/' . $this->tenant, $this->token)['organizationId'] ?? null;
        self::assertIsString($organization);

        return $organization;
    }

    private function roles(?Ulid $role = null): string
    {
        return sprintf('/v1/tenants/%s/roles', $this->tenant) . (null === $role ? '' : '/' . $role);
    }

    private function groupsUri(?Ulid $group = null): string
    {
        return sprintf('/v1/tenants/%s/groups', $this->tenant) . (null === $group ? '' : '/' . $group);
    }

    private function members(?Uuid $member = null): string
    {
        return sprintf('/v1/tenants/%s/members', $this->tenant) . (null === $member ? '' : '/' . $member->toRfc4122());
    }

    private function assignee(Ulid $role, Uuid|Ulid $assignee): string
    {
        return $this->roles($role) . ($assignee instanceof Ulid ? '/groups/' . $assignee : '/members/' . $assignee->toRfc4122());
    }

    private function object(Ulid $role): string
    {
        return sprintf('role:%s/%s', $this->tenant, $role);
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the tuples of the role itself, sorted
     */
    private function tuples(Ulid $role): array
    {
        return TupleReads::of(self::getContainer(), $this->object($role));
    }

    private function openFga(): OpenFgaClient
    {
        $client = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);

        return $client;
    }
}
