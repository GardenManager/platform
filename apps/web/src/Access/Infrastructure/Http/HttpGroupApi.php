<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Access\Application\View\GroupMember;
use GardenManager\Web\Access\Application\View\GroupMembers;
use GardenManager\Web\Access\Application\View\Groups;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\Members;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the groups of identity through its scoped client, which carries the access token of the session and the trace
 * context.
 */
final readonly class HttpGroupApi implements GroupApi, ResetInterface
{
    private AccessClient $api;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new AccessClient($client);
    }

    public function groups(Ulid $tenantId, ?string $cursor = null): Groups
    {
        $path = self::path($tenantId);
        $page = $this->api->page($path, $cursor);

        return new Groups(array_map(static fn(array $item): Group => AccessAnswers::group($path, $item), $page->items), $page->next, $page->previous);
    }

    public function group(Ulid $tenantId, Ulid $groupId): Group
    {
        $path = self::path($tenantId, $groupId);
        $group = $this->api->item($path);

        return AccessAnswers::group($path, $group->members, etag: $group->etag);
    }

    public function create(Ulid $tenantId, string $name, string $description, string $idempotencyKey): Ulid
    {
        $path = self::path($tenantId);

        return AccessAnswers::group($path, $this->api->changing()->create($path, $idempotencyKey, ['name' => $name, 'description' => $description]), 'POST')->id;
    }

    public function change(Ulid $tenantId, Ulid $groupId, string $etag, string $name, string $description): void
    {
        $this->api->changing()->change(self::path($tenantId, $groupId), $etag, ['name' => $name, 'description' => $description]);
    }

    public function delete(Ulid $tenantId, Ulid $groupId, bool $confirmed): void
    {
        $this->api->changing()->request('DELETE', self::path($tenantId, $groupId), ['query' => $confirmed ? ['confirm' => 'true'] : []]);
    }

    public function members(Ulid $tenantId, Ulid $groupId, ?string $cursor = null): GroupMembers
    {
        $path = self::path($tenantId, $groupId) . '/members';
        $page = $this->api->page($path, $cursor);

        return new GroupMembers(array_map(static fn(array $item): GroupMember => AccessAnswers::groupMember($path, $item), $page->items), $page->next, $page->previous);
    }

    public function candidates(Ulid $tenantId, Ulid $groupId, ?string $cursor = null): Members
    {
        $path = sprintf('v1/tenants/%s/members', $tenantId);
        $page = $this->api->page($path, $cursor, ['notInGroup' => (string) $groupId]);

        return new Members(array_map(static fn(array $item): Member => AccessAnswers::person($path, $item), $page->items), $page->next, $page->previous);
    }

    public function addMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): void
    {
        $this->api->changing()->request('PUT', self::member($tenantId, $groupId, $userId));
    }

    public function removeMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): void
    {
        $this->api->changing()->request('DELETE', self::member($tenantId, $groupId, $userId));
    }

    public function reset(): void
    {
        $this->api->reset();
    }

    private static function path(Ulid $tenantId, ?Ulid $groupId = null): string
    {
        return sprintf('v1/tenants/%s/groups', $tenantId) . (null === $groupId ? '' : '/' . $groupId);
    }

    private static function member(Ulid $tenantId, Ulid $groupId, Uuid $userId): string
    {
        return self::path($tenantId, $groupId) . '/members/' . $userId->toRfc4122();
    }
}
