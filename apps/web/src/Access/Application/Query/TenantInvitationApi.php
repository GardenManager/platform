<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Application\View\Invitations;
use Symfony\Component\Uid\Ulid;

/**
 * The invitations of the tenants of identity, called with the access token of the signed-in user, who needs the
 * permission can_manage_members of the tenant.
 */
interface TenantInvitationApi
{
    /**
     * GET /v1/tenants/{tenantId}/invitations: the first page of the open or the closed invitations, or the page of
     * $cursor.
     *
     * @param Invitation::OPEN|Invitation::CLOSED $state
     *
     * @throws ApiException
     */
    public function invitations(Ulid $tenantId, string $state, ?string $cursor = null): Invitations;

    /**
     * POST /v1/tenants/{tenantId}/invitations: invites whoever has the address by email.
     *
     * @throws ApiException
     */
    public function invite(Ulid $tenantId, string $email, string $idempotencyKey): void;

    /**
     * POST /v1/tenants/{tenantId}/invitations/{id}/resend: sends the open invitation again with a new link, which ends
     * the earlier one.
     *
     * @throws ApiException
     */
    public function resend(Ulid $tenantId, Ulid $invitationId, string $idempotencyKey): void;

    /**
     * POST /v1/tenants/{tenantId}/invitations/{id}/revoke: closes the open invitation, whose link no longer works.
     *
     * @throws ApiException
     */
    public function revoke(Ulid $tenantId, Ulid $invitationId, string $idempotencyKey): void;
}
