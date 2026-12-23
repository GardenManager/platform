<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Application\View\TenantMembers;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The members of the tenants of identity, called with the access token of the signed-in user. Every call needs the
 * permission can_view_members of the tenant.
 */
interface MemberApi
{
    /**
     * GET /v1/tenants/{tenantId}/members: the first page of the members, or the page of $cursor.
     *
     * @throws ApiException
     */
    public function members(Ulid $tenantId, ?string $cursor = null): TenantMembers;

    /**
     * GET /v1/tenants/{tenantId}/members/{userId}: a member with its roles and permissions.
     *
     * @throws ApiException
     */
    public function member(Ulid $tenantId, Uuid $userId): MemberAccess;
}
