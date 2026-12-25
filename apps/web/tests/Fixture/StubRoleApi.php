<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The roles of the tenant StubIdentityApi::TENANT_ID, their assignments and the access of the members of StubGroupApi,
 * which StubIdentityApi answers in the kernel tests as identity does, two items a page: a user without the permission of a
 * request is refused, a default role is locked, a name is given once, a role that is assigned is deleted only with
 * confirm=true, and a change names the version of the role that it was made on.
 */
final class StubRoleApi
{
    public const string ADMINISTRATOR = '01JF3Q7X8Y9Z0A1B2C3D4E5R0A';
    public const string AUDITOR = '01JF3Q7X8Y9Z0A1B2C3D4E5R0B';
    public const string ROLE_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5R1A';
    public const string CREATED_ROLE_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5R2B';
    private const array CATALOG = ['can_view_tenant', 'can_view_members', 'can_manage_tenant', 'can_delete_tenant', 'can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    /** @var array<string, array{id: string, tenantId: string, name: string|null, defaultRole: string|null, permissions: list<string>}> by id */
    private static array $roles = [];

    /** @var array<string, int> the version of each role, by id */
    private static array $versions = [];

    /** @var array<string, list<string>> the user ids and the group ids that each role is assigned to */
    private static array $assignees = [];

    /**
     * The two default roles and the role Greeters, which may manage the members, assigned to nobody.
     */
    public static function start(): void
    {
        self::$roles = [];
        self::$versions = [];
        self::$assignees = [];
        self::add(self::ADMINISTRATOR, null, ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'], 'administrator');
        self::add(self::AUDITOR, null, ['can_view_audit_log'], 'auditor');
        self::add(self::ROLE_ID, 'Greeters', ['can_manage_members']);
    }

    /**
     * @param list<string> $permissions
     */
    public static function add(string $id, ?string $name, array $permissions, ?string $defaultRole = null): void
    {
        self::$roles[$id] = ['id' => $id, 'tenantId' => StubIdentityApi::TENANT_ID, 'name' => $name, 'defaultRole' => $defaultRole, 'permissions' => $permissions];
        self::$versions[$id] = (self::$versions[$id] ?? 0) + 1;
        self::$assignees[$id] ??= [];
    }

    public static function assign(string $role, string ...$assignees): void
    {
        self::$assignees[$role] = [...self::$assignees[$role] ?? [], ...array_values($assignees)];
    }

    /**
     * @return list<string>
     */
    public static function assigneesOf(string $role = self::ROLE_ID): array
    {
        return self::$assignees[$role] ?? [];
    }

    /**
     * @return list<string> the ids of the roles that are assigned to the user or the group
     */
    public static function rolesOf(string $assignee): array
    {
        return array_keys(array_filter(self::$assignees, static fn(array $assignees): bool => in_array($assignee, $assignees, true)));
    }

    /**
     * Takes every role back from the user or the group, as when it is gone.
     */
    public static function forget(string $assignee): void
    {
        self::$assignees = array_map(static fn(array $assignees): array => array_values(array_diff($assignees, [$assignee])), self::$assignees);
    }

    /**
     * @return array{name: string|null, permissions: list<string>}|null
     */
    public static function role(string $id = self::ROLE_ID): ?array
    {
        $role = self::$roles[$id] ?? null;

        return null === $role ? null : ['name' => $role['name'], 'permissions' => $role['permissions']];
    }

    /**
     * The answer to a request of the roles, of their candidates or of a member of the tenant, or null for any other.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $json
     * @param list<string>            $permissions that the user holds
     */
    public static function answer(string $method, string $path, array $query, array $json, array $permissions, string $ifMatch = ''): ?MockResponse
    {
        $base = sprintf('%sv1/tenants/%s/', StubIdentityApi::BASE_URI, StubIdentityApi::TENANT_ID);
        if (!str_starts_with($path, $base)) {
            return null;
        }
        [$list, $id, $below, $assignee] = explode('/', substr($path, strlen($base)), 4) + ['', '', '', ''];
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        $may = static fn(string $permission): bool => in_array($permission, $permissions, true);
        $without = is_string($query['withoutRole'] ?? null) ? $query['withoutRole'] : null;

        return match (true) {
            'members' === $list && 'DELETE' === $method => $may('can_manage_members') ? StubGroupApi::removeFromTenant($id) : StubGroupApi::problem(403, 'permission-denied'),
            'members' === $list && '' !== $id => $may('can_view_members') ? self::member($id, $may('can_manage_members') || $may('can_manage_groups')) : StubGroupApi::problem(403, 'permission-denied'),
            'members' === $list && null === $without && !isset($query['notInGroup']) => $may('can_view_members') ? StubGroupApi::found($query['search'] ?? null, $cursor) : StubGroupApi::problem(403, 'permission-denied'),
            'groups' === $list && 'roles' === $below => $may('can_manage_groups') ? StubGroupApi::json(['roles' => array_map(self::named(...), self::rolesOf($id))]) : StubGroupApi::problem(403, 'permission-denied'),
            'roles' !== $list && null === $without => null,
            !$may('can_manage_roles') => StubGroupApi::problem(403, 'permission-denied'),
            'members' === $list => StubGroupApi::page(StubGroupApi::people(array_values(array_diff(StubGroupApi::tenantMembers(), self::assigneesOf((string) $without)))), $cursor),
            'groups' === $list => StubGroupApi::page(array_map(StubGroupApi::group(...), array_values(array_diff(array_column(StubGroupApi::groups(), 'id'), self::assigneesOf((string) $without)))), $cursor),
            '' === $id => 'POST' === $method ? self::create($json) : self::list($query, $cursor),
            !isset(self::$roles[$id]) => StubGroupApi::problem(404, 'role-not-found'),
            'assignees' === $below => self::assignees($id, $cursor),
            '' !== $below => self::assignment($method, $id, $below, $assignee),
            'PATCH' === $method => self::change($id, $json, $ifMatch),
            'DELETE' === $method => self::delete($id, 'true' === ($query['confirm'] ?? null)),
            default => self::item($id),
        };
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function list(array $query, ?string $cursor): MockResponse
    {
        $assigned = array_merge(...array_map(static fn(string $name): array => is_string($query[$name] ?? null) ? self::rolesOf($query[$name]) : [], ['unassignedToMember', 'unassignedToGroup']));

        return StubGroupApi::page(array_values(array_diff_key(self::$roles, array_flip($assigned))), $cursor);
    }

    private static function assignees(string $role, ?string $cursor): MockResponse
    {
        $assignees = self::assigneesOf($role);
        $groups = array_values(array_intersect($assignees, array_column(StubGroupApi::groups(), 'id')));

        return StubGroupApi::page(array_map(static function (string $assignee) use ($groups): array {
            if (in_array($assignee, $groups, true)) {
                return ['userId' => null, 'groupId' => $assignee, 'name' => StubGroupApi::group($assignee)['name'] ?? '', 'email' => null];
            }
            $person = StubGroupApi::people([$assignee])[0] ?? [];

            return ['userId' => $assignee, 'groupId' => null, 'name' => $person['displayName'] ?? null, 'email' => $person['email'] ?? null];
        }, $assignees), $cursor, ['memberCount' => count($assignees) - count($groups), 'groupCount' => count($groups)]);
    }

    private static function assignment(string $method, string $role, string $list, string $assignee): MockResponse
    {
        $known = 'members' === $list ? StubGroupApi::tenantMembers() : array_column(StubGroupApi::groups(), 'id');
        $assigned = in_array($assignee, self::assigneesOf($role), true);
        if ('PUT' === $method && !in_array($assignee, $known, true)) {
            return StubGroupApi::problem(404, 'members' === $list ? 'membership-not-found' : 'group-not-found');
        }
        if ('DELETE' === $method && !$assigned) {
            return StubGroupApi::problem(404, 'role-assignment-not-found');
        }
        if ('DELETE' === $method) {
            self::$assignees[$role] = array_values(array_diff(self::assigneesOf($role), [$assignee]));
        } elseif (!$assigned) {
            self::assign($role, $assignee);
        }

        return new MockResponse('', ['http_code' => 204]);
    }

    private static function member(string $user, bool $showsGroups): MockResponse
    {
        if (!in_array($user, StubGroupApi::tenantMembers(), true)) {
            return StubGroupApi::problem(404, 'membership-not-found');
        }
        $held = array_map(static fn(string $role): array => ['role' => self::named($role), 'group' => null], self::rolesOf($user));
        $groups = [];
        foreach (StubGroupApi::groups() as $group) {
            if (in_array($user, StubGroupApi::membersOf($group['id']), true)) {
                $groups[] = ['id' => $group['id'], 'name' => $group['name']];
                array_push($held, ...array_map(static fn(string $role): array => ['role' => self::named($role), 'group' => ['id' => $group['id'], 'name' => $group['name']]], self::rolesOf($group['id'])));
            }
        }
        $permissions = [];
        foreach (self::CATALOG as $permission) {
            $sources = 'can_view_tenant' === $permission ? [['type' => 'member', 'role' => null, 'group' => null]] : [];
            if (StubGroupApi::administers($user)) {
                $sources[] = ['type' => 'organization-admin', 'role' => null, 'group' => null];
            }
            foreach ($held as $one) {
                if (in_array($permission, self::$roles[$one['role']['id']]['permissions'] ?? [], true)) {
                    $sources[] = ['type' => 'role', ...$one];
                }
            }
            if ([] !== $sources) {
                $permissions[] = ['permission' => $permission, 'sources' => $sources];
            }
        }

        return StubGroupApi::json([...StubGroupApi::people([$user])[0] ?? [], 'groups' => $showsGroups ? $groups : null, 'roles' => $held, 'permissions' => $permissions]);
    }

    /**
     * @return array{id: string, name: string|null, defaultRole: string|null}
     */
    private static function named(string $role): array
    {
        return ['id' => $role, 'name' => self::$roles[$role]['name'] ?? null, 'defaultRole' => self::$roles[$role]['defaultRole'] ?? null];
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private static function create(array $json): MockResponse
    {
        if (in_array($json['name'] ?? null, array_column(self::$roles, 'name'), true)) {
            return StubGroupApi::problem(409, 'role-name-taken');
        }
        self::add(self::CREATED_ROLE_ID, is_string($json['name'] ?? null) ? $json['name'] : '', self::permissions($json));

        return StubGroupApi::json(self::$roles[self::CREATED_ROLE_ID] ?? [], 201);
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private static function change(string $role, array $json, string $ifMatch): MockResponse
    {
        if (self::etag($role) !== $ifMatch) {
            return StubGroupApi::problem('' === $ifMatch ? 428 : 412, '' === $ifMatch ? 'if-match-missing' : 'version-stale');
        }
        self::add($role, is_string($json['name'] ?? null) ? $json['name'] : '', self::permissions($json));

        return self::item($role);
    }

    /**
     * @param array<array-key, mixed> $json
     *
     * @return list<string>
     */
    private static function permissions(array $json): array
    {
        return is_array($json['permissions'] ?? null) ? array_values(array_filter($json['permissions'], is_string(...))) : [];
    }

    private static function delete(string $role, bool $confirmed): MockResponse
    {
        if (null !== (self::$roles[$role]['defaultRole'] ?? null)) {
            return StubGroupApi::problem(409, 'role-locked');
        }
        if (!$confirmed && [] !== self::assigneesOf($role)) {
            return StubGroupApi::problem(409, 'role-in-use');
        }
        unset(self::$roles[$role], self::$assignees[$role]);

        return new MockResponse('', ['http_code' => 204]);
    }

    private static function item(string $role): MockResponse
    {
        return new MockResponse(json_encode(self::$roles[$role] ?? [], JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json', 'ETag' => self::etag($role)]]);
    }

    private static function etag(string $role): string
    {
        return sprintf('"%d"', self::$versions[$role] ?? 0);
    }
}
