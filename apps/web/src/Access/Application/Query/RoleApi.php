<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\Groups;
use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Application\View\RoleAssignees;
use GardenManager\Web\Access\Application\View\Roles;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The roles of the tenants of identity and the members and groups they are assigned to, called with the access token of
 * the signed-in user. Every call needs the permission can_manage_roles of the tenant, and ofGroup() can_manage_groups.
 */
interface RoleApi
{
    /**
     * GET /v1/tenants/{tenantId}/roles: the first page of the roles, or the page of $cursor.
     *
     * @throws ApiException
     */
    public function roles(Ulid $tenantId, ?string $cursor = null): Roles;

    /**
     * GET /v1/tenants/{tenantId}/roles?unassignedToMember={userId} or ?unassignedToGroup={groupId}: those that are not
     * assigned to the member itself or to the group.
     *
     * @throws ApiException
     */
    public function unassigned(Ulid $tenantId, Uuid|Ulid $assignee, ?string $cursor = null): Roles;

    /**
     * GET /v1/tenants/{tenantId}/roles/{roleId}
     *
     * @throws ApiException
     */
    public function role(Ulid $tenantId, Ulid $roleId): Role;

    /**
     * POST /v1/tenants/{tenantId}/roles: creates a role and returns its id. A repeated $idempotencyKey gets the first
     * answer again.
     *
     * @param list<string> $permissions
     *
     * @throws ApiException
     */
    public function create(Ulid $tenantId, string $name, array $permissions, string $idempotencyKey): Ulid;

    /**
     * PATCH /v1/tenants/{tenantId}/roles/{roleId}: gives the role this name and these permissions, unless it changed
     * since it was read with $etag.
     *
     * @param list<string> $permissions
     *
     * @throws ApiException
     */
    public function change(Ulid $tenantId, Ulid $roleId, string $etag, string $name, array $permissions): void;

    /**
     * DELETE /v1/tenants/{tenantId}/roles/{roleId}: deletes the role, one that is assigned to someone only when
     * $confirmed.
     *
     * @throws ApiException
     */
    public function delete(Ulid $tenantId, Ulid $roleId, bool $confirmed): void;

    /**
     * GET /v1/tenants/{tenantId}/roles/{roleId}/assignees: the first page of the assignees, or the page of $cursor.
     *
     * @throws ApiException
     */
    public function assignees(Ulid $tenantId, Ulid $roleId, ?string $cursor = null): RoleAssignees;

    /**
     * GET /v1/tenants/{tenantId}/members?withoutRole={roleId}: the members of the tenant that the role is not assigned
     * to themselves.
     *
     * @throws ApiException
     */
    public function memberCandidates(Ulid $tenantId, Ulid $roleId, ?string $cursor = null): TenantMembers;

    /**
     * GET /v1/tenants/{tenantId}/groups?withoutRole={roleId}: the groups that the role is not assigned to.
     *
     * @throws ApiException
     */
    public function groupCandidates(Ulid $tenantId, Ulid $roleId, ?string $cursor = null): Groups;

    /**
     * GET /v1/tenants/{tenantId}/groups/{groupId}/roles: every role of the group.
     *
     * @return list<AssignedRole>
     *
     * @throws ApiException
     */
    public function ofGroup(Ulid $tenantId, Ulid $groupId): array;

    /**
     * PUT /v1/tenants/{tenantId}/roles/{roleId}/members/{userId} or /groups/{groupId}: assigns the role.
     *
     * @throws ApiException
     */
    public function assign(Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): void;

    /**
     * DELETE on the same path: takes the role back.
     *
     * @throws ApiException
     */
    public function unassign(Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): void;
}
