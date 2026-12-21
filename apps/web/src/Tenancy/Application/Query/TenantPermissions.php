<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\Query;

/**
 * The permissions that the signed-in user holds in the tenant of the page, which decide what the page shows; the APIs
 * check every permission again.
 */
interface TenantPermissions
{
    /**
     * Whether the user holds the permission, such as `can_view_audit_log`, in the tenant of the page: never outside a
     * tenant page, nor while identity cannot answer.
     */
    public function holds(string $permission): bool;
}
