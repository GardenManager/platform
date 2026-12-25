<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Tenancy\Application\View\MyTenants;
use GardenManager\Web\Tenancy\Application\View\TenantDetails;
use Symfony\Component\Uid\Ulid;

/**
 * The organizations and tenants of identity, called with the access token of the signed-in user.
 */
interface TenancyApi
{
    /**
     * GET /v1/me/tenants: the first page of the tenants of the user, or the page of $cursor.
     *
     * @throws ApiException
     */
    public function myTenants(?string $cursor = null): MyTenants;

    /**
     * GET /v1/tenants/{tenantId}/me/permissions: the permissions of the tenant that the user holds, such as
     * `can_view_audit_log`.
     *
     * @return list<string>
     *
     * @throws ApiException
     */
    public function myPermissions(Ulid $tenantId): array;

    /**
     * POST /v1/tenants/{tenantId}/me/session: records in the audit log of the tenant that the user entered it.
     *
     * @throws ApiException
     */
    public function enterTenant(Ulid $tenantId): void;

    /**
     * POST /v1/me/sign-up: creates the personal organization of the user and its tenant, unless the user has them.
     *
     * @throws ApiException
     */
    public function signUp(): void;

    /**
     * POST /v1/organizations: creates an organization and returns its id. A repeated $idempotencyKey gets the first
     * answer again.
     *
     * @throws ApiException
     */
    public function createOrganization(string $name, string $idempotencyKey): Ulid;

    /**
     * POST /v1/organizations/{organizationId}/tenants: creates a tenant of the organization, owned by the user, and
     * returns its id. A repeated $idempotencyKey gets the first answer again.
     *
     * @throws ApiException
     */
    public function createTenant(Ulid $organizationId, string $name, string $idempotencyKey): Ulid;

    /**
     * GET /v1/tenants/{tenantId}
     *
     * @throws ApiException
     */
    public function tenant(Ulid $tenantId): TenantDetails;

    /**
     * PATCH /v1/tenants/{tenantId}: gives the tenant another name, unless it changed since it was read with $etag.
     *
     * @throws ApiException
     */
    public function renameTenant(Ulid $tenantId, string $etag, string $name): void;

    /**
     * DELETE /v1/me/tenants/{id}: ends the membership of the user in the tenant, with their groups and roles.
     *
     * @throws ApiException
     */
    public function leaveTenant(Ulid $tenantId): void;

    /**
     * PUT /v1/organizations/{organizationId}/tenants/{id}/deletion: deletes the tenant, which its name confirms. The user
     * holds can_delete_tenants of the organization.
     *
     * @throws ApiException
     */
    public function deleteTenant(Ulid $organizationId, Ulid $tenantId, string $name): void;
}
