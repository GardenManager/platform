<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Application\View\Group;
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
 * context. The page of a list last read is read once per request, as the page of web and its table ask for the same page,
 * until a call of this client changes a group.
 */
final class HttpGroupApi implements GroupApi, ResetInterface
{
    private readonly ApiClient $api;

    /** @var array{string, CursorPage}|null the path and the query of the page last read, and the page */
    private ?array $last = null;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new ApiClient($client);
    }

    public function groups(Ulid $tenantId, ?string $cursor = null): Groups
    {
        $path = self::path($tenantId);
        $page = $this->page($path, self::cursor($cursor));

        return new Groups(array_map(static fn(array $item): Group => self::item('GET', $path, $item), $page->items), $page->next, $page->previous);
    }

    public function group(Ulid $tenantId, Ulid $groupId): Group
    {
        $path = self::path($tenantId, $groupId);

        return self::item('GET', $path, $this->api->request('GET', $path));
    }

    public function create(Ulid $tenantId, string $name, string $description): Ulid
    {
        $this->last = null;
        $path = self::path($tenantId);

        return self::item('POST', $path, $this->api->request('POST', $path, ['json' => ['name' => $name, 'description' => $description]]))->id;
    }

    public function change(Ulid $tenantId, Ulid $groupId, string $name, string $description): void
    {
        $this->last = null;
        $this->api->request('PATCH', self::path($tenantId, $groupId), [
            'body' => json_encode(['name' => $name, 'description' => $description], JSON_THROW_ON_ERROR),
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
    }

    public function delete(Ulid $tenantId, Ulid $groupId, bool $confirmed): void
    {
        $this->last = null;
        $this->api->request('DELETE', self::path($tenantId, $groupId), ['query' => $confirmed ? ['confirm' => 'true'] : []]);
    }

    public function members(Ulid $tenantId, Ulid $groupId, ?string $cursor = null): Members
    {
        return $this->people(self::path($tenantId, $groupId) . '/members', self::cursor($cursor));
    }

    public function candidates(Ulid $tenantId, Ulid $groupId, ?string $cursor = null): Members
    {
        return $this->people(sprintf('v1/tenants/%s/members', $tenantId), ['notInGroup' => (string) $groupId, ...self::cursor($cursor)]);
    }

    public function addMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): void
    {
        $this->last = null;
        $this->api->request('PUT', self::member($tenantId, $groupId, $userId));
    }

    public function removeMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): void
    {
        $this->last = null;
        $this->api->request('DELETE', self::member($tenantId, $groupId, $userId));
    }

    public function reset(): void
    {
        $this->last = null;
    }

    /**
     * @param array<string, string> $query
     */
    private function people(string $path, array $query): Members
    {
        $page = $this->page($path, $query);

        return new Members(array_map(static fn(array $item): Member => self::person($path, $item), $page->items), $page->next, $page->previous);
    }

    /**
     * @param array<string, string> $query
     */
    private function page(string $path, array $query): CursorPage
    {
        $key = $path . '?' . http_build_query($query);
        if (null === $this->last || $key !== $this->last[0]) {
            $this->last = [$key, $this->api->page($path, ['query' => $query])];
        }

        return $this->last[1];
    }

    private static function path(Ulid $tenantId, ?Ulid $groupId = null): string
    {
        return sprintf('v1/tenants/%s/groups', $tenantId) . (null === $groupId ? '' : '/' . $groupId);
    }

    private static function member(Ulid $tenantId, Ulid $groupId, Uuid $userId): string
    {
        return self::path($tenantId, $groupId) . '/members/' . $userId->toRfc4122();
    }

    /**
     * @return array<string, string>
     */
    private static function cursor(?string $cursor): array
    {
        return null === $cursor || '' === $cursor ? [] : ['cursor' => $cursor];
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function item(string $method, string $path, array $item): Group
    {
        $id = $item['id'] ?? null;
        $name = $item['name'] ?? null;
        $description = $item['description'] ?? null;
        $memberCount = $item['memberCount'] ?? null;
        if (!is_string($id) || !Ulid::isValid($id, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) || !is_string($name) || !is_string($description) || !is_int($memberCount)) {
            throw ApiTransportFailed::unexpectedResponse($method, $path, 'POST' === $method ? 201 : 200, 'with a group that is not {id, name, description, memberCount}');
        }

        return new Group(Ulid::fromString($id), $name, $description, $memberCount);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function person(string $path, array $item): Member
    {
        $userId = $item['userId'] ?? null;
        $displayName = $item['displayName'] ?? null;
        $email = $item['email'] ?? null;
        if (!is_string($userId) || !Uuid::isValid($userId, Uuid::FORMAT_RFC_4122) || (null !== $displayName && !is_string($displayName)) || (null !== $email && !is_string($email))) {
            throw ApiTransportFailed::unexpectedResponse('GET', $path, 200, 'with a member that is not {userId, displayName, email}');
        }

        return new Member(Uuid::fromString($userId), $displayName, $email);
    }
}
