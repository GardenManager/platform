<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The groups of the tenant StubIdentityApi::TENANT_ID and the members of that tenant, which StubIdentityApi answers in
 * the kernel tests as identity does, two items a page: a user without can_manage_groups is refused, a name is given
 * once, a group takes in members of the tenant only, one with members is deleted only with confirm=true, and a change
 * names the version of the group that it was made on. lastOwner() makes a member the last owner, own() several of them owners and
 * administer() one an admin of the organization.
 */
final class StubGroupApi
{
    public const string GROUP_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5G1A';
    public const string CREATED_GROUP_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5G2B';
    public const string SAM = '7c1f4a52-93d6-5e08-b1a7-2f6d8c0e4b39';
    public const string KIM = '0e3b9d17-4c68-5af2-9d35-8b7a1c2e6f40';
    public const string LEE = '5a8d2e61-0f94-5b7c-8e13-c4d9f0a7b826';
    private const int PER_PAGE = 2;

    /** @var array<string, array{id: string, tenantId: string, name: string, description: string}> by id */
    private static array $groups = [];

    /** @var array<string, int> the version of the name and the description of each group, by id */
    private static array $versions = [];

    /** @var array<string, list<string>> the user ids in each group */
    private static array $members = [];

    /** @var array<string, array{displayName: string|null, email: string|null}> by user id */
    private static array $people = [];

    /** @var list<string> the user ids of the members whom the group claim put into a group */
    private static array $claimed = [];

    /** @var list<string> the user ids of the owners of the tenant */
    private static array $owners = [];

    /** @var list<string> the user ids of the admins of the organization */
    private static array $administrators = [];

    /**
     * One group without members, in a tenant of three members, one of whom has neither a name nor an email.
     */
    public static function start(): void
    {
        self::$groups = [];
        self::$versions = [];
        self::$members = [];
        self::$claimed = [];
        self::$owners = [];
        self::$administrators = [];
        self::add(self::GROUP_ID, 'Pruners', "Prune the orchard.\nIn winter.");
        self::$people = [
            self::SAM => ['displayName' => 'Sam Moss', 'email' => 'sam@example.com'],
            self::KIM => ['displayName' => null, 'email' => 'kim@example.com'],
            self::LEE => ['displayName' => null, 'email' => null],
        ];
    }

    public static function add(string $id, string $name, string $description = ''): void
    {
        self::$groups[$id] = ['id' => $id, 'tenantId' => StubIdentityApi::TENANT_ID, 'name' => $name, 'description' => $description];
        self::$versions[$id] = (self::$versions[$id] ?? 0) + 1;
        self::$members[$id] ??= [];
    }

    public static function join(string ...$users): void
    {
        self::$members[self::GROUP_ID] = [...self::$members[self::GROUP_ID] ?? [], ...array_values($users)];
    }

    /**
     * Puts the users into the group as the group claim of their tokens does.
     */
    public static function joinByClaim(string ...$users): void
    {
        self::join(...$users);
        self::$claimed = [...self::$claimed, ...array_values($users)];
    }

    /**
     * Takes the user out of the tenant and its groups, as when they left meanwhile.
     */
    public static function leaveTenant(string $user): void
    {
        unset(self::$people[$user]);
        self::$members = array_map(static fn(array $members): array => array_values(array_diff($members, [$user])), self::$members);
    }

    public static function joinTenant(string $user, string $name, ?string $email = null): void
    {
        self::$people[$user] = ['displayName' => $name, 'email' => $email];
    }

    public static function lastOwner(string $user): void
    {
        self::$owners = [$user];
    }

    public static function administer(string $user): void
    {
        self::$administrators[] = $user;
    }

    public static function administers(string $user): bool
    {
        return in_array($user, self::$administrators, true);
    }

    public static function own(string ...$users): void
    {
        self::$owners = array_values($users);
    }

    /**
     * @return list<string>
     */
    public static function owners(): array
    {
        return self::$owners;
    }

    /**
     * The answer to a request of the owners of the tenant, or null for any other request.
     *
     * @param array<array-key, mixed> $json
     */
    public static function ownership(string $method, string $path, array $json, bool $permitted): ?MockResponse
    {
        if (1 !== preg_match(sprintf('#^%sv1/tenants/%s/(?:owners(?:/([0-9a-f-]{36}))?|transfer-ownership)$#D', preg_quote(StubIdentityApi::BASE_URI, '#'), StubIdentityApi::TENANT_ID), $path, $parts)) {
            return null;
        }
        if (!$permitted) {
            return self::problem(403, 'permission-denied');
        }
        [$from, $to] = 'POST' === $method ? [$json['fromUserId'] ?? null, $json['toUserId'] ?? null] : [$parts[1] ?? null, $parts[1] ?? null];
        if ('GET' === $method) {
            return self::json(['owners' => array_map(static fn(array $person): array => array_diff_key($person, ['role' => true]), self::people(self::$owners))]);
        }
        if ('' === $from) {
            return StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [['propertyPath' => 'fromUserId', 'code' => 'c1051bb4-d103-4f74-8988-acbcafc7fdc3', 'message' => 'This value should not be blank.']]]);
        }
        if (!is_string($from) || !is_string($to) || !isset(self::$people[$to])) {
            return self::problem(404, 'membership-not-found');
        }
        if ('PUT' !== $method && !in_array($from, self::$owners, true)) {
            return self::problem(404, 'tenant-owner-not-found');
        }
        if ('DELETE' === $method && 1 === count(self::$owners)) {
            return self::problem(409, 'tenant-last-owner');
        }
        $left = 'PUT' === $method ? self::$owners : array_values(array_diff(self::$owners, [$from]));
        if ('PUT' !== $method && $from === (StubIdentityApi::user()['principalId'] ?? null)) {
            StubIdentityApi::permissions(['can_view_tenant']);
        }
        self::$owners = 'DELETE' === $method ? $left : array_values(array_unique([...$left, $to]));

        return new MockResponse('', ['http_code' => 204]);
    }

    public static function removeFromTenant(string $user): MockResponse
    {
        if (!isset(self::$people[$user])) {
            return self::problem(404, 'membership-not-found');
        }
        if ([$user] === self::$owners) {
            return self::problem(409, 'tenant-last-owner');
        }
        self::leaveTenant($user);
        StubRoleApi::forget($user);

        return new MockResponse('', ['http_code' => 204]);
    }

    /**
     * The members whose name or email has the text, or all of them; one with a control character is refused.
     */
    public static function found(mixed $search, ?string $cursor): MockResponse
    {
        $search = is_string($search) ? $search : '';
        if (1 === preg_match('/[[:cntrl:]]/', $search)) {
            return StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [['propertyPath' => 'search', 'code' => null, 'message' => 'The search has a control character.']]]);
        }

        return self::page(self::people(array_keys(array_filter(self::$people, static fn(array $person): bool => '' === $search || str_contains(mb_strtolower($person['displayName'] . "\n" . $person['email']), mb_strtolower($search))))), $cursor);
    }

    /**
     * @return list<string>
     */
    public static function membersOf(string $group = self::GROUP_ID): array
    {
        return self::$members[$group] ?? [];
    }

    /**
     * @return list<array{id: string, tenantId: string, name: string, description: string}>
     */
    public static function groups(): array
    {
        return array_values(self::$groups);
    }

    /**
     * The answer to a request of the groups or the members of the tenant, or null for any other request.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $json
     */
    public static function answer(string $method, string $path, array $query, array $json, bool $permitted, string $ifMatch = ''): ?MockResponse
    {
        if (1 !== preg_match(sprintf('#^%sv1/tenants/%s/(groups|members)(?:/([0-9A-Z]{26})(/members(?:/([0-9a-f-]{36}))?)?)?$#D', preg_quote(StubIdentityApi::BASE_URI, '#'), StubIdentityApi::TENANT_ID), $path, $parts)) {
            return null;
        }
        if (!$permitted) {
            return self::problem(403, 'permission-denied');
        }
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        [$list, $group, $below, $user] = [$parts[1] ?? '', $parts[2] ?? '', $parts[3] ?? '', $parts[4] ?? ''];
        if ('members' === $list) {
            $notIn = is_string($query['notInGroup'] ?? null) ? $query['notInGroup'] : '';

            return self::page(self::people(array_values(array_diff(array_keys(self::$people), self::$members[$notIn] ?? []))), $cursor);
        }
        if ('' === $group) {
            return 'POST' === $method ? self::create($json) : self::page(array_map(self::group(...), array_keys(self::$groups)), $cursor);
        }
        if (!isset(self::$groups[$group])) {
            return self::problem(404, 'group-not-found');
        }
        if ('' === $below) {
            return match ($method) {
                'PATCH' => self::change($group, $json, $ifMatch),
                'DELETE' => self::delete($group, 'true' === ($query['confirm'] ?? null)),
                default => self::item($group),
            };
        }

        return match ($method) {
            'PUT' => self::put($group, $user),
            'DELETE' => self::take($group, $user),
            default => self::page(array_map(static fn(array $person): array => [...$person, 'origin' => in_array($person['userId'] ?? null, self::$claimed, true) ? 'claim' : 'manual'], self::people(self::$members[$group] ?? [])), $cursor),
        };
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private static function create(array $json): MockResponse
    {
        $name = is_string($json['name'] ?? null) ? $json['name'] : '';
        if (in_array($name, array_column(self::$groups, 'name'), true)) {
            return self::problem(409, 'group-name-taken');
        }
        self::add(self::CREATED_GROUP_ID, $name, is_string($json['description'] ?? null) ? $json['description'] : '');

        return self::json(self::group(self::CREATED_GROUP_ID), 201);
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private static function change(string $group, array $json, string $ifMatch): MockResponse
    {
        if (self::etag($group) !== $ifMatch) {
            return '' === $ifMatch ? self::problem(428, 'if-match-missing') : self::problem(412, 'version-stale');
        }
        foreach (self::$groups as $id => $other) {
            if ($id !== $group && $other['name'] === ($json['name'] ?? null)) {
                return self::problem(409, 'group-name-taken');
            }
        }
        self::add($group, is_string($json['name'] ?? null) ? $json['name'] : '', is_string($json['description'] ?? null) ? $json['description'] : '');

        return self::item($group);
    }

    private static function item(string $group): MockResponse
    {
        return new MockResponse(json_encode(self::group($group), JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json', 'ETag' => self::etag($group)]]);
    }

    private static function etag(string $group): string
    {
        return sprintf('"%d"', self::$versions[$group] ?? 0);
    }

    private static function delete(string $group, bool $confirmed): MockResponse
    {
        if (!$confirmed && ([] !== (self::$members[$group] ?? []) || [] !== StubRoleApi::rolesOf($group))) {
            return self::problem(409, 'group-in-use');
        }
        unset(self::$groups[$group], self::$members[$group]);
        StubRoleApi::forget($group);

        return new MockResponse('', ['http_code' => 204]);
    }

    private static function put(string $group, string $user): MockResponse
    {
        if (!isset(self::$people[$user])) {
            return self::problem(404, 'membership-not-found');
        }
        if (!in_array($user, self::$members[$group] ?? [], true)) {
            self::$members[$group][] = $user;
        }

        return new MockResponse('', ['http_code' => 204]);
    }

    private static function take(string $group, string $user): MockResponse
    {
        if (!in_array($user, self::$members[$group] ?? [], true)) {
            return self::problem(404, 'group-member-not-found');
        }
        self::$members[$group] = array_values(array_diff(self::membersOf($group), [$user]));

        return new MockResponse('', ['http_code' => 204]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function group(string $id): array
    {
        return [...self::$groups[$id] ?? [], 'memberCount' => count(self::$members[$id] ?? [])];
    }

    /**
     * @param list<string> $users
     *
     * @return list<array<string, mixed>>
     */
    public static function people(array $users): array
    {
        return array_map(static fn(string $user): array => ['userId' => $user, ...self::$people[$user] ?? ['displayName' => null, 'email' => null], 'role' => in_array($user, self::$owners, true) ? 'owner' : 'member'], $users);
    }

    /**
     * @return list<string> the user ids of the members of the tenant
     */
    public static function tenantMembers(): array
    {
        return array_keys(self::$people);
    }

    /**
     * The page of the cursor "page-<n>", or the first; a page past the end is empty.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed>       $also  what the answer holds besides the page
     */
    public static function page(array $items, ?string $cursor, array $also = []): MockResponse
    {
        $index = null !== $cursor && 1 === preg_match('/^page-(\d+)$/D', $cursor, $match) ? (int) $match[1] : 0;
        $page = array_slice($items, $index * self::PER_PAGE, self::PER_PAGE);

        return self::json([
            'items' => $page,
            'next' => count($items) > ($index + 1) * self::PER_PAGE ? 'page-' . ($index + 1) : null,
            'previous' => $index > 0 && [] !== $page ? 'page-' . ($index - 1) : null,
            ...$also,
        ]);
    }

    public static function problem(int $status, string $type): MockResponse
    {
        return StubIdentityApi::problem($status, ['type' => $type, 'title' => $type, 'status' => $status, 'detail' => 'The detail of the API.']);
    }

    /**
     * @param array<string, mixed> $members
     */
    public static function json(array $members, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }
}
