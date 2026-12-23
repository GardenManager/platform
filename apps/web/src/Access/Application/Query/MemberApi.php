<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The members of the tenants of identity, called with the access token of the signed-in user. Reading them needs the
 * permission can_view_members of the tenant, removing one can_manage_members.
 */
interface MemberApi
{
    /**
     * GET /v1/tenants/{tenantId}/members: the first page of the members, or the page of $cursor; with $search, only of
     * those whose name or email has it.
     *
     * @throws ApiException
     */
    public function members(Ulid $tenantId, ?string $cursor = null, ?string $search = null): TenantMembers;

    /**
     * GET /v1/tenants/{tenantId}/members/{userId}: a member with its groups, roles and permissions.
     *
     * @throws ApiException
     */
    public function member(Ulid $tenantId, Uuid $userId): MemberAccess;

    /**
     * DELETE /v1/tenants/{tenantId}/members/{userId}: removes the member with its groups and roles.
     *
     * @throws ApiException
     */
    public function remove(Ulid $tenantId, Uuid $userId): void;
}
