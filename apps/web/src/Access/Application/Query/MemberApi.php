<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The members of the tenants of identity, called with the access token of the signed-in user. Reading them needs the
 * permission can_view_members of the tenant, removing one can_manage_members, and its owners can_manage_tenant.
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

    /**
     * GET /v1/tenants/{tenantId}/owners: every owner, in the order they joined the tenant.
     *
     * @return list<Member>
     *
     * @throws ApiException
     */
    public function owners(Ulid $tenantId): array;

    /**
     * PUT /v1/tenants/{tenantId}/owners/{userId}: makes the member an owner.
     *
     * @throws ApiException
     */
    public function promote(Ulid $tenantId, Uuid $userId): void;

    /**
     * DELETE /v1/tenants/{tenantId}/owners/{userId}: makes the owner a member.
     *
     * @throws ApiException
     */
    public function demote(Ulid $tenantId, Uuid $userId): void;

    /**
     * POST /v1/tenants/{tenantId}/transfer-ownership: makes the member an owner in place of the owner; without an owner
     * identity refuses it.
     *
     * @throws ApiException
     */
    public function transfer(Ulid $tenantId, ?Uuid $from, Uuid $to, string $idempotencyKey): void;
}
