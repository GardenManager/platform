<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Application\View\AssignedGroup;
use GardenManager\Web\Access\Application\View\HeldPermission;
use GardenManager\Web\Access\Application\View\HeldRole;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Application\View\PermissionSource;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the members of a tenant of identity through its scoped client, which carries the access token of the session and
 * the trace context.
 */
final readonly class HttpMemberApi implements MemberApi, ResetInterface
{
    private AccessClient $api;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new AccessClient($client);
    }

    public function members(Ulid $tenantId, ?string $cursor = null, ?string $search = null): TenantMembers
    {
        $path = sprintf('v1/tenants/%s/members', $tenantId);

        return AccessAnswers::tenantMembers($path, $this->api->page($path, $cursor, null === $search ? [] : ['search' => $search]));
    }

    public function member(Ulid $tenantId, Uuid $userId): MemberAccess
    {
        $path = sprintf('v1/tenants/%s/members/%s', $tenantId, $userId->toRfc4122());
        $member = $this->api->read($path);

        return new MemberAccess(
            AccessAnswers::tenantMember($path, $member),
            array_map(static fn(array $group): AssignedGroup => self::group($path, $group), AccessAnswers::objects($path, $member['groups'] ?? [])),
            array_map(static fn(array $held): HeldRole => self::held($path, $held), AccessAnswers::objects($path, $member['roles'] ?? null)),
            array_map(static fn(array $held): HeldPermission => self::permission($path, $held), AccessAnswers::objects($path, $member['permissions'] ?? null)),
        );
    }

    public function remove(Ulid $tenantId, Uuid $userId): void
    {
        $this->api->changing()->request('DELETE', sprintf('v1/tenants/%s/members/%s', $tenantId, $userId->toRfc4122()));
    }

    public function owners(Ulid $tenantId): array
    {
        $path = sprintf('v1/tenants/%s/owners', $tenantId);

        return array_map(static fn(array $owner): Member => AccessAnswers::person($path, $owner), AccessAnswers::objects($path, $this->api->read($path)['owners'] ?? null));
    }

    public function promote(Ulid $tenantId, Uuid $userId): void
    {
        $this->api->changing()->request('PUT', sprintf('v1/tenants/%s/owners/%s', $tenantId, $userId->toRfc4122()));
    }

    public function demote(Ulid $tenantId, Uuid $userId): void
    {
        $this->api->changing()->request('DELETE', sprintf('v1/tenants/%s/owners/%s', $tenantId, $userId->toRfc4122()));
    }

    public function transfer(Ulid $tenantId, ?Uuid $from, Uuid $to, string $idempotencyKey): void
    {
        $this->api->changing()->create(sprintf('v1/tenants/%s/transfer-ownership', $tenantId), $idempotencyKey, ['fromUserId' => $from?->toRfc4122() ?? '', 'toUserId' => $to->toRfc4122()]);
    }

    public function reset(): void
    {
        $this->api->reset();
    }

    /**
     * @param array<array-key, mixed> $held
     */
    private static function held(string $path, array $held): HeldRole
    {
        $group = $held['group'] ?? null;
        if (null === $group) {
            return new HeldRole(AccessAnswers::role($path, $held['role'] ?? null), null);
        }

        return new HeldRole(AccessAnswers::role($path, $held['role'] ?? null), self::group($path, $group));
    }

    private static function group(string $path, mixed $group): AssignedGroup
    {
        $id = is_array($group) ? AccessAnswers::id($group['id'] ?? null) : null;
        $name = is_array($group) ? $group['name'] ?? null : null;

        return null !== $id && is_string($name) ? new AssignedGroup($id, $name) : throw AccessClient::unexpected($path, 'a group that is not {id, name}');
    }

    /**
     * @param array<array-key, mixed> $held
     */
    private static function permission(string $path, array $held): HeldPermission
    {
        $permission = $held['permission'] ?? null;

        return new HeldPermission(
            is_string($permission) ? $permission : throw AccessClient::unexpected($path, 'a permission without its name'),
            array_map(static function (array $source) use ($path): PermissionSource {
                $type = $source['type'] ?? null;

                return new PermissionSource(is_string($type) ? $type : throw AccessClient::unexpected($path, 'a source without its type'), null === ($source['role'] ?? null) ? null : self::held($path, $source));
            }, AccessAnswers::objects($path, $held['sources'] ?? null)),
        );
    }
}
