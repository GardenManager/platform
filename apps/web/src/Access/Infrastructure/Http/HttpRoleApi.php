<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\AssignedGroup;
use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Access\Application\View\Groups;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Application\View\RoleAssignees;
use GardenManager\Web\Access\Application\View\Roles;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the roles of identity through its scoped client, which carries the access token of the session and the trace
 * context.
 */
final readonly class HttpRoleApi implements RoleApi, ResetInterface
{
    private AccessClient $api;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new AccessClient($client);
    }

    public function roles(Ulid $tenantId, ?string $cursor = null): Roles
    {
        return $this->list($tenantId, $cursor);
    }

    public function unassigned(Ulid $tenantId, Uuid|Ulid $assignee, ?string $cursor = null): Roles
    {
        return $this->list($tenantId, $cursor, $assignee instanceof Ulid ? ['unassignedToGroup' => (string) $assignee] : ['unassignedToMember' => $assignee->toRfc4122()]);
    }

    public function role(Ulid $tenantId, Ulid $roleId): Role
    {
        $path = self::path($tenantId, $roleId);
        $role = $this->api->item($path);

        return self::of($path, $role->members, etag: $role->etag);
    }

    public function create(Ulid $tenantId, string $name, array $permissions, string $idempotencyKey): Ulid
    {
        $path = self::path($tenantId);

        return self::of($path, $this->api->changing()->create($path, $idempotencyKey, ['name' => $name, 'permissions' => $permissions]), 'POST')->named->id;
    }

    public function change(Ulid $tenantId, Ulid $roleId, string $etag, string $name, array $permissions): void
    {
        $this->api->changing()->change(self::path($tenantId, $roleId), $etag, ['name' => $name, 'permissions' => $permissions]);
    }

    public function delete(Ulid $tenantId, Ulid $roleId, bool $confirmed): void
    {
        $this->api->changing()->request('DELETE', self::path($tenantId, $roleId), ['query' => $confirmed ? ['confirm' => 'true'] : []]);
    }

    public function assignees(Ulid $tenantId, Ulid $roleId, ?string $cursor = null): RoleAssignees
    {
        $path = self::path($tenantId, $roleId) . '/assignees';
        $page = $this->api->page($path, $cursor);
        $counts = $this->api->read($path, null === $cursor || '' === $cursor ? [] : ['cursor' => $cursor]);
        [$memberCount, $groupCount] = [$counts['memberCount'] ?? null, $counts['groupCount'] ?? null];
        if (!is_int($memberCount) || !is_int($groupCount)) {
            throw AccessClient::unexpected($path, 'assignees without their number');
        }

        return new RoleAssignees(array_map(static fn(array $item): Member|AssignedGroup => self::assignee($path, $item), $page->items), $memberCount, $groupCount, $page->next, $page->previous);
    }

    public function memberCandidates(Ulid $tenantId, Ulid $roleId, ?string $cursor = null): TenantMembers
    {
        $path = sprintf('v1/tenants/%s/members', $tenantId);

        return AccessAnswers::tenantMembers($path, $this->api->page($path, $cursor, ['withoutRole' => (string) $roleId]));
    }

    public function groupCandidates(Ulid $tenantId, Ulid $roleId, ?string $cursor = null): Groups
    {
        $path = sprintf('v1/tenants/%s/groups', $tenantId);
        $page = $this->api->page($path, $cursor, ['withoutRole' => (string) $roleId]);

        return new Groups(array_map(static fn(array $item): Group => AccessAnswers::group($path, $item), $page->items), $page->next, $page->previous);
    }

    public function ofGroup(Ulid $tenantId, Ulid $groupId): array
    {
        $path = sprintf('v1/tenants/%s/groups/%s/roles', $tenantId, $groupId);

        return array_map(static fn(array $role): AssignedRole => AccessAnswers::role($path, $role), AccessAnswers::objects($path, $this->api->read($path)['roles'] ?? null));
    }

    public function assign(Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): void
    {
        $this->api->changing()->request('PUT', self::assignment($tenantId, $roleId, $assignee));
    }

    public function unassign(Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): void
    {
        $this->api->changing()->request('DELETE', self::assignment($tenantId, $roleId, $assignee));
    }

    public function reset(): void
    {
        $this->api->reset();
    }

    /**
     * @param array<string, string> $query
     */
    private function list(Ulid $tenantId, ?string $cursor, array $query = []): Roles
    {
        $path = self::path($tenantId);
        $page = $this->api->page($path, $cursor, $query);

        return new Roles(array_map(static fn(array $item): Role => self::of($path, $item), $page->items), $page->next, $page->previous);
    }

    /**
     * @param array<array-key, mixed> $item
     */
    private static function of(string $path, array $item, string $method = 'GET', string $etag = ''): Role
    {
        $permissions = $item['permissions'] ?? null;

        return new Role(
            AccessAnswers::role($path, $item, $method),
            array_map(
                static fn(mixed $permission): string => is_string($permission) ? $permission : throw AccessClient::unexpected($path, 'a permission that is no text', $method),
                is_array($permissions) ? array_values($permissions) : throw AccessClient::unexpected($path, 'a role without its permissions', $method),
            ),
            $etag,
        );
    }

    /**
     * @param array<array-key, mixed> $item
     */
    private static function assignee(string $path, array $item): Member|AssignedGroup
    {
        if (null === ($item['groupId'] ?? null)) {
            return AccessAnswers::person($path, [...$item, 'displayName' => $item['name'] ?? null]);
        }
        $id = AccessAnswers::id($item['groupId']);
        $name = $item['name'] ?? null;

        return null !== $id && is_string($name) ? new AssignedGroup($id, $name) : throw AccessClient::unexpected($path, 'a group that is not {groupId, name}');
    }

    private static function path(Ulid $tenantId, ?Ulid $roleId = null): string
    {
        return sprintf('v1/tenants/%s/roles', $tenantId) . (null === $roleId ? '' : '/' . $roleId);
    }

    private static function assignment(Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): string
    {
        return self::path($tenantId, $roleId) . ($assignee instanceof Ulid ? '/groups/' . $assignee : '/members/' . $assignee->toRfc4122());
    }
}
