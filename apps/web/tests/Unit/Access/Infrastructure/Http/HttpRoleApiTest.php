<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Access\Infrastructure\Http;

use Closure;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Access\Application\View\AssignedGroup;
use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Access\Application\View\Groups;
use GardenManager\Web\Access\Application\View\HeldPermission;
use GardenManager\Web\Access\Application\View\HeldRole;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Application\View\PermissionSource;
use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Application\View\RoleAssignees;
use GardenManager\Web\Access\Application\View\Roles;
use GardenManager\Web\Access\Application\View\TenantMember;
use GardenManager\Web\Access\Application\View\TenantMembers;
use GardenManager\Web\Access\Infrastructure\Http\AccessAnswers;
use GardenManager\Web\Access\Infrastructure\Http\AccessClient;
use GardenManager\Web\Access\Infrastructure\Http\HttpMemberApi;
use GardenManager\Web\Access\Infrastructure\Http\HttpRoleApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HttpRoleApi::class)]
#[CoversClass(HttpMemberApi::class)]
#[CoversClass(AccessClient::class)]
#[CoversClass(AccessAnswers::class)]
final class HttpRoleApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string PREFIX = 'v1/tenants/' . self::TENANT . '/';
    private const string ROLE = '01JF3Q7X8Y9Z0A1B2C3D4E5R1A';
    private const string GROUP = '01JF3Q7X8Y9Z0A1B2C3D4E5G1A';
    private const string USER = '7c1f4a52-93d6-5e08-b1a7-2f6d8c0e4b39';
    private const array ITEM = ['id' => self::ROLE, 'tenantId' => self::TENANT, 'name' => 'Greeters', 'defaultRole' => null, 'permissions' => ['can_manage_members']];
    private const array PERSON = ['userId' => self::USER, 'displayName' => 'Sam Moss', 'email' => null, 'role' => 'member'];

    /** @var list<array{string, string, string}> the method, the path below the base URI and the body of each request */
    private array $requests = [];

    public function testReadsTheRolesAndWhatTheyAreAssignedTo(): void
    {
        [$tenant, $role, $group, $user] = self::ids();
        $named = new AssignedRole($role, 'Greeters', null);
        $api = new HttpRoleApi($this->client(static fn(string $path): array => match (true) {
            str_contains($path, '/assignees') => ['items' => [['userId' => self::USER, 'groupId' => null, 'name' => 'Sam Moss', 'email' => null], ['userId' => null, 'groupId' => self::GROUP, 'name' => 'Pruners', 'email' => null]], 'memberCount' => 7, 'groupCount' => 1, 'next' => 'a1', 'previous' => null],
            str_contains($path, 'members?') => ['items' => [self::PERSON], 'next' => null, 'previous' => null],
            str_contains($path, 'groups?') => ['items' => [['id' => self::GROUP, 'name' => 'Pruners', 'description' => '', 'memberCount' => 2]], 'next' => null, 'previous' => null],
            str_contains($path, 'groups/') => ['roles' => [['id' => self::ROLE, 'name' => null, 'defaultRole' => 'auditor']]],
            str_ends_with($path, self::ROLE) => self::ITEM,
            default => ['items' => [self::ITEM], 'next' => null, 'previous' => 'b0'],
        }));

        self::assertEquals(new Roles([new Role($named, ['can_manage_members'])], null, 'b0'), $api->roles($tenant, 'a0'));
        self::assertEquals(new Role($named, ['can_manage_members'], '"4"'), $api->role($tenant, $role));
        self::assertEquals(new RoleAssignees([new Member($user, 'Sam Moss', null), new AssignedGroup($group, 'Pruners')], 7, 1, 'a1'), $api->assignees($tenant, $role));
        self::assertEquals(new TenantMembers([new TenantMember(new Member($user, 'Sam Moss', null), 'member')]), $api->memberCandidates($tenant, $role));
        self::assertEquals(new Groups([new Group($group, 'Pruners', '', 2)]), $api->groupCandidates($tenant, $role));
        self::assertEquals([new AssignedRole($role, null, 'auditor')], $api->ofGroup($tenant, $group));
        $api->unassigned($tenant, $user);
        $api->unassigned($tenant, $group, 'a2');
        $api->assignees($tenant, $role);

        self::assertSame([
            'roles?cursor=a0', 'roles/' . self::ROLE, 'roles/' . self::ROLE . '/assignees', 'members?withoutRole=' . self::ROLE, 'groups?withoutRole=' . self::ROLE, 'groups/' . self::GROUP . '/roles',
            'roles?unassignedToMember=' . self::USER, 'roles?unassignedToGroup=' . self::GROUP . '&cursor=a2',
        ], $this->paths(), 'The assignees are read once.');
    }

    public function testSendsEachChangeAndReadsAgainAfterIt(): void
    {
        [$tenant, $role, $group, $user] = self::ids();
        $api = new HttpRoleApi($this->client(static fn(string $path): array => str_contains($path, 'cursor') ? ['items' => [], 'next' => null, 'previous' => null] : self::ITEM));
        $changes = [
            static fn() => self::assertTrue($role->equals($api->create($tenant, 'Greeters', ['can_manage_members'], 'key-1'))),
            static fn() => $api->change($tenant, $role, '"4"', 'Helpers', []),
            static fn() => $api->assign($tenant, $role, $user),
            static fn() => $api->assign($tenant, $role, $group),
            static fn() => $api->unassign($tenant, $role, $user),
            static fn() => $api->unassign($tenant, $role, $group),
            static fn() => $api->delete($tenant, $role, false),
            static fn() => $api->delete($tenant, $role, true),
            $api->reset(...),
        ];
        foreach ($changes as $change) {
            $api->roles($tenant, 'a0');
            $api->roles($tenant, 'a0');
            $change();
        }

        $path = 'roles/' . self::ROLE;
        self::assertCount(count($changes), array_filter($this->paths(), static fn(string $read): bool => 'roles?cursor=a0' === $read));
        self::assertSame([
            ['POST', 'roles', '{"name":"Greeters","permissions":["can_manage_members"]}'],
            ['PATCH', $path, '{"name":"Helpers","permissions":[]}'],
            ['PUT', $path . '/members/' . self::USER, ''],
            ['PUT', $path . '/groups/' . self::GROUP, ''],
            ['DELETE', $path . '/members/' . self::USER, ''],
            ['DELETE', $path . '/groups/' . self::GROUP, ''],
            ['DELETE', $path, ''],
            ['DELETE', $path . '?confirm=true', ''],
        ], array_values(array_filter($this->requests, static fn(array $request): bool => 'GET' !== $request[0])));
    }

    public function testReadsAMemberWithItsRolesAndPermissions(): void
    {
        [$tenant, $role, $group, $user] = self::ids();
        $named = ['id' => self::ROLE, 'name' => 'Greeters', 'defaultRole' => null];
        $through = ['id' => self::GROUP, 'name' => 'Pruners'];
        $api = new HttpMemberApi($this->client(static fn(string $path): array => str_ends_with($path, self::USER)
            ? [...self::PERSON, 'groups' => [$through], 'roles' => [['role' => $named, 'group' => $through], ['role' => $named, 'group' => null]], 'permissions' => [['permission' => 'can_view_tenant', 'sources' => [['type' => 'member', 'role' => null, 'group' => null], ['type' => 'role', 'role' => $named, 'group' => $through]]]]]
            : ['items' => [self::PERSON], 'next' => 'a1', 'previous' => null]));
        $member = new TenantMember(new Member($user, 'Sam Moss', null), 'member');
        $held = new HeldRole(new AssignedRole($role, 'Greeters', null), new AssignedGroup($group, 'Pruners'));

        self::assertEquals(new TenantMembers([$member], 'a1'), $api->members($tenant));
        $api->members($tenant, 'a1', 'moss & co');
        self::assertEquals(new MemberAccess($member, [new AssignedGroup($group, 'Pruners')], [$held, new HeldRole(new AssignedRole($role, 'Greeters', null), null)], [new HeldPermission('can_view_tenant', [new PermissionSource('member'), new PermissionSource('role', $held)])]), $api->member($tenant, $user));
        $api->member($tenant, $user);
        $api->reset();
        $api->member($tenant, $user);
        $api->remove($tenant, $user);
        $api->member($tenant, $user);
        self::assertSame(['members', 'members?search=moss%20%26%20co&cursor=a1', ...array_fill(0, 3, 'members/' . self::USER)], $this->paths());
        self::assertContains(['DELETE', 'members/' . self::USER, ''], $this->requests);
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[TestWith([['id' => 'greeters']])]
    #[TestWith([['name' => 7]])]
    #[TestWith([['defaultRole' => 7]])]
    #[TestWith([['permissions' => null]])]
    #[TestWith([['permissions' => [7]]])]
    public function testARoleThatIsNoneIsAFailureOfTheTransport(array $changed): void
    {
        $api = new HttpRoleApi($this->client(static fn(): array => [...self::ITEM, ...$changed]));

        $this->expectException(ApiTransportFailed::class);
        $api->role(self::ids()[0], self::ids()[1]);
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[TestWith([['role' => null]])]
    #[TestWith([['userId' => 'sam']])]
    #[TestWith([['roles' => null]])]
    #[TestWith([['roles' => ['greeters']]])]
    #[TestWith([['roles' => [['role' => ['id' => self::ROLE, 'name' => null, 'defaultRole' => null], 'group' => ['id' => 'pruners', 'name' => 'Pruners']]]]])]
    #[TestWith([['permissions' => [['sources' => []]]]])]
    #[TestWith([['permissions' => [['permission' => 'can_view_tenant', 'sources' => [[]]]]]])]
    public function testAMemberThatIsNoneIsAFailureOfTheTransport(array $changed): void
    {
        $api = new HttpMemberApi($this->client(static fn(): array => [...self::PERSON, 'roles' => [], 'permissions' => [], ...$changed]));

        $this->expectException(ApiTransportFailed::class);
        $api->member(self::ids()[0], self::ids()[3]);
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[TestWith([['memberCount' => null]])]
    #[TestWith([['items' => null]])]
    #[TestWith([['items' => [['userId' => null, 'groupId' => 'pruners', 'name' => 'Pruners', 'email' => null]]]])]
    public function testAssigneesThatAreNoneAreAFailureOfTheTransport(array $changed): void
    {
        $api = new HttpRoleApi($this->client(static fn(): array => ['items' => [], 'memberCount' => 0, 'groupCount' => 0, 'next' => null, 'previous' => null, ...$changed]));

        $this->expectException(ApiTransportFailed::class);
        $api->assignees(self::ids()[0], self::ids()[1]);
    }

    /**
     * @return array{Ulid, Ulid, Ulid, Uuid} the tenant, the role, the group and the user
     */
    private static function ids(): array
    {
        return [Ulid::fromString(self::TENANT), Ulid::fromString(self::ROLE), Ulid::fromString(self::GROUP), Uuid::fromString(self::USER)];
    }

    /**
     * @return list<string> the paths that were read, below the tenant
     */
    private function paths(): array
    {
        return array_column(array_filter($this->requests, static fn(array $request): bool => 'GET' === $request[0]), 1);
    }

    /**
     * @param Closure(string): array<string, mixed> $answer to the path of a request
     */
    private function client(Closure $answer): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            self::assertStringStartsWith(self::BASE_URI . self::PREFIX, $url);
            $path = substr($url, strlen(self::BASE_URI . self::PREFIX));
            $body = $options['body'] ?? '';
            $this->requests[] = [$method, $path, is_string($body) ? $body : ''];
            if (in_array($method, ['PUT', 'DELETE'], true)) {
                return new MockResponse('', ['http_code' => 204]);
            }

            return new MockResponse(json_encode($answer($path), JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json', 'ETag' => '"4"']]);
        }, self::BASE_URI);
    }
}
