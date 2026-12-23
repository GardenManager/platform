<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Access\Application\View\GroupMember;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\TenantMember;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The parts of the answers of identity that several clients of the Access module read.
 */
final class AccessAnswers
{
    /**
     * @param array<array-key, mixed> $item
     */
    public static function group(string $path, array $item, string $method = 'GET', string $etag = ''): Group
    {
        [$name, $description, $memberCount] = [$item['name'] ?? null, $item['description'] ?? null, $item['memberCount'] ?? null];
        $id = self::id($item['id'] ?? null);
        if (null === $id || !is_string($name) || !is_string($description) || !is_int($memberCount)) {
            throw AccessClient::unexpected($path, 'a group that is not {id, name, description, memberCount}', $method);
        }

        return new Group($id, $name, $description, $memberCount, $etag);
    }

    /**
     * @param array<array-key, mixed> $item
     */
    public static function person(string $path, array $item): Member
    {
        [$userId, $displayName, $email] = [$item['userId'] ?? null, $item['displayName'] ?? null, $item['email'] ?? null];
        if (!is_string($userId) || !Uuid::isValid($userId, Uuid::FORMAT_RFC_4122) || (null !== $displayName && !is_string($displayName)) || (null !== $email && !is_string($email))) {
            throw AccessClient::unexpected($path, 'a member that is not {userId, displayName, email}');
        }

        return new Member(Uuid::fromString($userId), $displayName, $email);
    }

    /**
     * @param array<array-key, mixed> $item
     */
    public static function groupMember(string $path, array $item): GroupMember
    {
        $origin = $item['origin'] ?? null;

        return new GroupMember(self::person($path, $item), is_string($origin) ? $origin : throw AccessClient::unexpected($path, 'a member of a group without the origin'));
    }

    /**
     * @param array<array-key, mixed> $item
     */
    public static function tenantMember(string $path, array $item): TenantMember
    {
        $membership = $item['role'] ?? null;

        return new TenantMember(self::person($path, $item), is_string($membership) ? $membership : throw AccessClient::unexpected($path, 'a member without its role'));
    }

    public static function tenantMembers(string $path, CursorPage $page): TenantMembers
    {
        return new TenantMembers(array_map(static fn(array $item): TenantMember => self::tenantMember($path, $item), $page->items), $page->next, $page->previous);
    }

    public static function role(string $path, mixed $role, string $method = 'GET'): AssignedRole
    {
        $role = is_array($role) ? $role : [];
        [$name, $defaultRole] = [$role['name'] ?? null, $role['defaultRole'] ?? null];
        $id = self::id($role['id'] ?? null);
        if (null === $id || (null !== $name && !is_string($name)) || (null !== $defaultRole && !is_string($defaultRole))) {
            throw AccessClient::unexpected($path, 'a role that is not {id, name, defaultRole}', $method);
        }

        return new AssignedRole($id, $name, $defaultRole);
    }

    /**
     * @return list<array<array-key, mixed>> the JSON objects of the list
     */
    public static function objects(string $path, mixed $list): array
    {
        return array_map(
            static fn(mixed $item): array => is_array($item) ? $item : throw AccessClient::unexpected($path, 'a list of what is no object'),
            is_array($list) && array_is_list($list) ? $list : throw AccessClient::unexpected($path, 'something else in place of a list'),
        );
    }

    public static function id(mixed $id): ?Ulid
    {
        return is_string($id) && Ulid::isValid($id, Ulid::FORMAT_BASE_32) ? Ulid::fromString($id) : null;
    }
}
