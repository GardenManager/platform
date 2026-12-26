<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use LogicException;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The API of identity in the kernel tests, as the mock response factory of its scoped client. Like identity it answers
 * the login hook, the renewal of the session and GET /v1/me with the user that start() sets, and a request without a bearer token with a 401
 * problem; answer() replaces the answer of one endpoint. It keeps the tenants of the user, one active tenant after
 * start(), which tenants() replaces: GET /v1/me/tenants lists them in pages of TENANTS_PER_PAGE, the sign-up adds a
 * personal tenant to a user without one, a new tenant is added, both provisioning until settle(), GET answers one of them with its ETag and
 * a rename with that ETag changes the name. In each of the tenants
 * the user holds the permissions that permissions() sets, every permission of the catalog after start(), and in any
 * other tenant the membership gate refuses, also the report that the user entered it. It knows the token of one invitation, which invitation() sets: accepting it
 * adds its tenant to the user's, once. StubGroupApi keeps the groups of the tenant, StubRoleApi its
 * roles and StubInvitationApi its invitations. It records every request it
 * receives.
 */
final class StubIdentityApi
{
    public const string BASE_URI = 'https://api.test/identity/';
    public const string ME = self::BASE_URI . 'v1/me';
    public const string SESSION = self::BASE_URI . 'v1/me/session';
    public const string MY_TENANTS = self::BASE_URI . 'v1/me/tenants';
    public const string SIGN_UP = self::BASE_URI . 'v1/me/sign-up';
    public const string ORGANIZATIONS = self::BASE_URI . 'v1/organizations';
    public const string PREVIEW_INVITATION = self::BASE_URI . 'v1/me/preview-invitation';
    public const string ACCEPT_INVITATION = self::BASE_URI . 'v1/me/accept-invitation';
    /** The tenant of the user after start(). */
    public const string TENANT_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    public const string TENANT_NAME = 'North plots';
    /** The personal tenant of a sign-up, the organization and the tenant that a creation answers. */
    public const string SIGNED_UP_TENANT_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5F7H';
    public const string ORGANIZATION_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5F8J';
    public const string CREATED_TENANT_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5F9K';
    /** The tenant of the invitation. */
    public const string INVITING_TENANT_ID = '01JF3Q7X8Y9Z0A1B2C3D4E5FAM';
    public const string INVITING_TENANT_NAME = 'South plots';
    public const int TENANTS_PER_PAGE = 2;
    /** The catalog of GET /v1/tenants/{tenantId}/me/permissions. */
    public const array EVERY_PERMISSION = ['can_view_tenant', 'can_view_members', 'can_manage_tenant', 'can_delete_tenant', 'can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    private static string $principalId = '';
    private static ?string $displayName = null;
    private static ?string $email = null;

    /** @var list<array{id: string, name: string, status: string, access: string}> */
    private static array $tenants = [];

    /** @var array<string, int> how often each tenant was renamed, by id */
    private static array $renames = [];

    /** @var list<string> */
    private static array $permissions = [];

    private static ?string $invitationToken = null;
    private static ?string $inviterName = null;

    /** @var array<string, MockResponse> by method and URL */
    private static array $answers = [];

    /** @var list<array{method: string, url: string, headers: array<string, list<string>>, body: string}> */
    private static array $requests = [];

    /**
     * Forgets the earlier requests and answers, and answers for this user record.
     */
    public static function start(string $principalId, ?string $displayName, ?string $email = null): void
    {
        self::$principalId = $principalId;
        self::$displayName = $displayName;
        self::$email = $email;
        self::$answers = [];
        self::$requests = [];
        self::$tenants = [['id' => self::TENANT_ID, 'name' => self::TENANT_NAME, 'status' => 'active', 'access' => 'member']];
        self::$renames = [];
        self::$permissions = self::EVERY_PERMISSION;
        self::$invitationToken = null;
        self::$inviterName = null;
        RevokedAccessToken::forget();
        StubGroupApi::start();
        StubRoleApi::start();
        StubInvitationApi::start();
    }

    /**
     * Invites whoever presents the token to the tenant INVITING_TENANT_ID.
     */
    public static function invitation(string $token, ?string $inviterName = 'Sam Example'): void
    {
        self::$invitationToken = $token;
        self::$inviterName = $inviterName;
    }

    /**
     * Replaces the permissions that the user holds in each of their tenants.
     *
     * @param list<string> $permissions
     */
    public static function permissions(array $permissions): void
    {
        self::$permissions = $permissions;
    }

    /**
     * The URL of the permissions of the user in the tenant.
     */
    public static function myPermissions(string $tenantId): string
    {
        return sprintf('%sv1/tenants/%s/me/permissions', self::BASE_URI, $tenantId);
    }

    /**
     * The URL that takes the report that the user entered the tenant.
     */
    public static function enteredTenant(string $tenantId): string
    {
        return sprintf('%sv1/tenants/%s/me/session', self::BASE_URI, $tenantId);
    }

    /**
     * @return list<string> the tenants that web reported the user to have entered, by URL
     */
    public static function reportedSwitches(): array
    {
        return array_column(array_filter(self::$requests, static fn(array $request): bool => 'POST' === $request['method'] && str_ends_with($request['url'], '/me/session') && self::SESSION !== $request['url']), 'url');
    }

    /**
     * Replaces the tenants of the user, each of a membership unless its access says otherwise.
     *
     * @param list<array{id: string, name: string, status: string, access?: string}> $tenants
     */
    public static function tenants(array $tenants): void
    {
        self::$tenants = array_map(static fn(array $tenant): array => $tenant + ['access' => 'member'], $tenants);
    }

    /**
     * Ends the provisioning of a tenant: active, with the user as its owner, or failed.
     */
    public static function settle(string $tenantId, string $status = 'active'): void
    {
        self::$tenants = array_map(static fn(array $tenant): array => $tenantId === $tenant['id'] ? array_replace($tenant, ['status' => $status, 'access' => 'active' === $status ? 'member' : $tenant['access']]) : $tenant, self::$tenants);
    }

    /**
     * @return list<array{id: string, name: string, status: string, access: string}>
     */
    public static function currentTenants(): array
    {
        return self::$tenants;
    }

    /**
     * Answers every later request of $method to $url with $response.
     */
    public static function answer(string $method, string $url, MockResponse $response): void
    {
        self::$answers[$method . ' ' . $url] = $response;
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(): array
    {
        return ['principalId' => self::$principalId, 'displayName' => self::$displayName, 'email' => self::$email];
    }

    /**
     * @param array<string, mixed>  $members
     * @param array<string, string> $headers
     */
    public static function problem(int $status, array $members, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['Content-Type' => 'application/problem+json', ...$headers],
        ]);
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, list<string>>, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * @return array{method: string, url: string, headers: array<string, list<string>>, body: string}
     */
    public static function lastRequest(): array
    {
        $request = end(self::$requests);

        return false === $request ? throw new LogicException('identity received no request.') : $request;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        $headers = [];
        $normalized = $options['normalized_headers'] ?? [];
        foreach (is_array($normalized) ? $normalized : [] as $name => $lines) {
            foreach (is_array($lines) ? $lines : [] as $line) {
                $headers[(string) $name][] = is_string($line) ? (string) preg_replace('/^[^:]+:\s*/', '', $line) : '';
            }
        }
        $body = $options['body'] ?? '';
        self::$requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => is_string($body) ? $body : '?'];

        $answer = self::$answers[$method . ' ' . $url] ?? null;
        if (null !== $answer) {
            return $answer;
        }
        if (!isset($headers['authorization']) || RevokedAccessToken::isRefused($url, $headers['authorization'][0])) {
            return self::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401], ['WWW-Authenticate' => 'Bearer']);
        }

        $path = (string) strtok($url, '?');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $json = json_decode(is_string($body) && '' !== $body ? $body : '{}', true);
        $name = is_array($json) && is_string($json['name'] ?? null) ? $json['name'] : '';
        $token = is_array($json) && is_string($json['token'] ?? null) ? $json['token'] : '';

        return match (true) {
            'POST ' . self::SESSION === $method . ' ' . $path, 'PUT ' . self::SESSION === $method . ' ' . $path, 'GET ' . self::ME === $method . ' ' . $path => self::json(self::user()),
            'DELETE ' . self::SESSION === $method . ' ' . $path => new MockResponse('', ['http_code' => 204]),
            'GET ' . self::MY_TENANTS === $method . ' ' . $path => self::page(is_string($query['cursor'] ?? null) ? $query['cursor'] : null),
            'POST ' . self::SIGN_UP === $method . ' ' . $path => self::signUp(),
            'DELETE' === $method && 1 === preg_match('#^' . preg_quote(self::MY_TENANTS, '#') . '/([0-9A-Z]{26})$#', $path, $tenant) => self::leave($tenant[1]),
            'POST ' . self::PREVIEW_INVITATION === $method . ' ' . $path => self::presented($token, false),
            'POST ' . self::ACCEPT_INVITATION === $method . ' ' . $path => self::presented($token, true),
            'POST ' . self::ORGANIZATIONS === $method . ' ' . $path => self::json(['id' => self::ORGANIZATION_ID, 'name' => $name, 'personal' => false, 'createdAt' => '2026-12-13T10:00:00+00:00'], 201),
            'POST' === $method && 1 === preg_match('#^' . preg_quote(self::ORGANIZATIONS, '#') . '/([0-9A-Z]{26})/tenants$#', $path, $organization) => self::createTenant($organization[1], $name),
            'PUT' === $method && 1 === preg_match('#^' . preg_quote(self::ORGANIZATIONS, '#') . '/[0-9A-Z]{26}/tenants/([0-9A-Z]{26})/deletion$#', $path, $tenant) => self::delete($tenant[1], $name),
            'PATCH' === $method && 1 === preg_match('#^' . preg_quote(self::BASE_URI, '#') . 'v1/tenants/([0-9A-Z]{26})$#', $path, $tenant) => self::rename($tenant[1], $name, $headers['if-match'][0] ?? ''),
            'GET' === $method && 1 === preg_match('#^' . preg_quote(self::BASE_URI, '#') . 'v1/tenants/([0-9A-Z]{26})$#', $path, $tenant) => self::tenant($tenant[1]),
            'GET' === $method && 1 === preg_match('#^' . preg_quote(self::BASE_URI, '#') . 'v1/tenants/([0-9A-Z]{26})/me/permissions$#', $path, $tenant) => self::permissionsIn($tenant[1]),
            'POST' === $method && 1 === preg_match('#^' . preg_quote(self::BASE_URI, '#') . 'v1/tenants/([0-9A-Z]{26})/me/session$#', $path, $tenant) => self::enter($tenant[1]),
            default => StubInvitationApi::answer($method, $path, $query, is_array($json) ? $json : [], in_array('can_manage_members', self::$permissions, true), $headers['idempotency-key'][0] ?? '') ?? StubGroupApi::ownership($method, $path, is_array($json) ? $json : [], in_array('can_manage_tenant', self::$permissions, true)) ?? StubRoleApi::answer($method, $path, $query, is_array($json) ? $json : [], self::$permissions, $headers['if-match'][0] ?? '') ?? StubGroupApi::answer($method, $path, $query, is_array($json) ? $json : [], in_array('can_manage_groups', self::$permissions, true), $headers['if-match'][0] ?? '') ?? self::problem(404, ['type' => 'not-found', 'title' => 'Not Found', 'status' => 404]),
        };
    }

    /**
     * @param array<string, mixed> $members
     */
    private static function json(array $members, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($members, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * The page of the cursor "page-<n>", or the first.
     */
    private static function page(?string $cursor): MockResponse
    {
        $index = null !== $cursor && 1 === preg_match('/^page-(\d+)$/D', $cursor, $match) ? (int) $match[1] : 0;
        $last = max(0, intdiv(count(self::$tenants) - 1, self::TENANTS_PER_PAGE));

        return self::json([
            'items' => array_slice(self::$tenants, $index * self::TENANTS_PER_PAGE, self::TENANTS_PER_PAGE),
            'next' => $index < $last ? 'page-' . ($index + 1) : null,
            'previous' => $index > 0 ? 'page-' . ($index - 1) : null,
        ]);
    }

    private static function signUp(): MockResponse
    {
        $name = self::$displayName ?? self::$email ?? 'Personal';
        if ([] === self::$tenants) {
            self::$tenants[] = ['id' => self::SIGNED_UP_TENANT_ID, 'name' => $name, 'status' => 'provisioning', 'access' => 'organization-admin'];
        }

        return self::json(['id' => self::ORGANIZATION_ID, 'name' => $name, 'personal' => true, 'createdAt' => '2026-12-13T10:00:00+00:00']);
    }

    /**
     * The last owner stays, and an admin of the organization keeps the tenant without the membership.
     */
    private static function leave(string $tenantId): MockResponse
    {
        if (!in_array('member', array_column(array_filter(self::$tenants, static fn(array $tenant): bool => $tenant['id'] === $tenantId), 'access'), true)) {
            return self::problem(404, ['type' => 'membership-not-found', 'title' => 'Membership not found', 'status' => 404]);
        }
        if ([self::$principalId] === StubGroupApi::owners()) {
            return self::problem(409, ['type' => 'tenant-last-owner', 'title' => 'Last owner of the tenant', 'status' => 409]);
        }
        $administers = StubGroupApi::administers(self::$principalId);
        self::$tenants = array_values(array_filter(self::$tenants, static fn(array $tenant): bool => $administers || $tenant['id'] !== $tenantId));
        self::$tenants = array_map(static fn(array $tenant): array => $tenant['id'] === $tenantId ? ['access' => 'organization-admin'] + $tenant : $tenant, self::$tenants);
        StubGroupApi::leaveTenant(self::$principalId);

        return new MockResponse('', ['http_code' => 204]);
    }

    private static function presented(string $token, bool $accept): MockResponse
    {
        if (null === self::$invitationToken || $token !== self::$invitationToken) {
            return self::problem(404, ['type' => 'invitation-not-found', 'title' => 'Invitation not found', 'status' => 404]);
        }
        if (in_array(self::INVITING_TENANT_ID, array_column(self::$tenants, 'id'), true)) {
            return self::problem(410, ['type' => 'invitation-already-accepted', 'title' => 'Invitation already accepted', 'status' => 410]);
        }
        if (!$accept) {
            return self::json(['tenantId' => self::INVITING_TENANT_ID, 'tenantName' => self::INVITING_TENANT_NAME, 'inviterName' => self::$inviterName, 'expiresAt' => '2026-12-29T10:00:00+00:00', 'member' => false]);
        }
        self::$tenants[] = ['id' => self::INVITING_TENANT_ID, 'name' => self::INVITING_TENANT_NAME, 'status' => 'active', 'access' => 'member'];

        return self::json(['tenantId' => self::INVITING_TENANT_ID]);
    }

    private static function createTenant(string $organizationId, string $name): MockResponse
    {
        self::$tenants[] = ['id' => self::CREATED_TENANT_ID, 'name' => $name, 'status' => 'provisioning', 'access' => 'organization-admin'];

        return self::json(['id' => self::CREATED_TENANT_ID, 'organizationId' => $organizationId, 'name' => $name, 'status' => 'provisioning'], 201);
    }

    private static function permissionsIn(string $tenantId): MockResponse
    {
        return in_array($tenantId, array_column(self::$tenants, 'id'), true)
            ? self::json(['permissions' => self::$permissions])
            : self::revoked();
    }

    private static function enter(string $tenantId): MockResponse
    {
        return in_array($tenantId, array_column(self::$tenants, 'id'), true) ? new MockResponse('', ['http_code' => 204]) : self::revoked();
    }

    private static function revoked(): MockResponse
    {
        return self::problem(403, ['type' => 'tenant-access-revoked', 'title' => 'Tenant access revoked', 'status' => 403, 'detail' => 'You are no member of this tenant.']);
    }

    /**
     * Renames the tenant as someone else would, which makes the ETag of an open form stale.
     */
    public static function renameMeanwhile(string $tenantId, string $name): void
    {
        self::$tenants = array_map(static fn(array $tenant): array => $tenant['id'] === $tenantId ? ['name' => $name] + $tenant : $tenant, self::$tenants);
        self::$renames[$tenantId] = (self::$renames[$tenantId] ?? 0) + 1;
    }

    private static function etag(string $tenantId): string
    {
        return sprintf('"%d"', 1 + (self::$renames[$tenantId] ?? 0));
    }

    private static function delete(string $tenantId, string $name): MockResponse
    {
        if (!in_array($name, array_column(array_filter(self::$tenants, static fn(array $tenant): bool => $tenant['id'] === $tenantId), 'name'), true)) {
            return self::problem(422, ['type' => 'tenant-name-not-confirmed', 'title' => 'Name of the tenant not confirmed', 'status' => 422]);
        }
        self::$tenants = array_map(static fn(array $tenant): array => $tenant['id'] === $tenantId ? array_replace($tenant, ['status' => 'deleting']) : $tenant, self::$tenants);

        return new MockResponse('', ['http_code' => 202]);
    }

    private static function rename(string $tenantId, string $name, string $ifMatch): MockResponse
    {
        if (self::etag($tenantId) !== $ifMatch) {
            return '' === $ifMatch
                ? self::problem(428, ['type' => 'if-match-missing', 'title' => 'If-Match missing', 'status' => 428])
                : self::problem(412, ['type' => 'version-stale', 'title' => 'Version stale', 'status' => 412]);
        }
        self::renameMeanwhile($tenantId, $name);

        return self::tenant($tenantId);
    }

    private static function tenant(string $tenantId): MockResponse
    {
        foreach (self::$tenants as $tenant) {
            if ($tenant['id'] === $tenantId) {
                return new MockResponse(json_encode(['id' => $tenantId, 'organizationId' => self::ORGANIZATION_ID, 'name' => $tenant['name'], 'status' => $tenant['status']], JSON_THROW_ON_ERROR), [
                    'response_headers' => ['Content-Type' => 'application/json', 'ETag' => self::etag($tenantId)],
                ]);
            }
        }

        return self::problem(404, ['type' => 'tenant-not-found', 'title' => 'Tenant not found', 'status' => 404]);
    }
}
