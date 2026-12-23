<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Access\Application\View\GroupMembers;
use GardenManager\Web\Access\Application\View\Groups;
use GardenManager\Web\Access\Application\View\Members;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The groups of the tenants of identity and their members, called with the access token of the signed-in user. Every
 * call needs the permission can_manage_groups of the tenant.
 */
interface GroupApi
{
    /**
     * GET /v1/tenants/{tenantId}/groups: the first page of the groups, or the page of $cursor.
     *
     * @throws ApiException
     */
    public function groups(Ulid $tenantId, ?string $cursor = null): Groups;

    /**
     * GET /v1/tenants/{tenantId}/groups/{groupId}
     *
     * @throws ApiException
     */
    public function group(Ulid $tenantId, Ulid $groupId): Group;

    /**
     * POST /v1/tenants/{tenantId}/groups: creates a group and returns its id. A repeated $idempotencyKey gets the first
     * answer again.
     *
     * @throws ApiException
     */
    public function create(Ulid $tenantId, string $name, string $description, string $idempotencyKey): Ulid;

    /**
     * PATCH /v1/tenants/{tenantId}/groups/{groupId}: gives the group this name and description, unless it
     * changed since it was read with $etag.
     *
     * @throws ApiException
     */
    public function change(Ulid $tenantId, Ulid $groupId, string $etag, string $name, string $description): void;

    /**
     * DELETE /v1/tenants/{tenantId}/groups/{groupId}: deletes the group, one with members only when $confirmed.
     *
     * @throws ApiException
     */
    public function delete(Ulid $tenantId, Ulid $groupId, bool $confirmed): void;

    /**
     * GET /v1/tenants/{tenantId}/groups/{groupId}/members: the first page of the members of the group, or the page of
     * $cursor.
     *
     * @throws ApiException
     */
    public function members(Ulid $tenantId, Ulid $groupId, ?string $cursor = null): GroupMembers;

    /**
     * GET /v1/tenants/{tenantId}/members?notInGroup={groupId}: the first page of the members of the tenant who are not
     * in the group, or the page of $cursor.
     *
     * @throws ApiException
     */
    public function candidates(Ulid $tenantId, Ulid $groupId, ?string $cursor = null): Members;

    /**
     * PUT /v1/tenants/{tenantId}/groups/{groupId}/members/{userId}: puts the member of the tenant into the group.
     *
     * @throws ApiException
     */
    public function addMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): void;

    /**
     * DELETE /v1/tenants/{tenantId}/groups/{groupId}/members/{userId}: takes the user out of the group.
     *
     * @throws ApiException
     */
    public function removeMember(Ulid $tenantId, Ulid $groupId, Uuid $userId): void;
}
