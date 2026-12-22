<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Tenancy\Application\View\PresentedInvitation;
use SensitiveParameter;
use Symfony\Component\Uid\Ulid;

/**
 * The invitation of a token that the signed-in user presents to identity.
 */
interface InvitationApi
{
    /**
     * POST /v1/me/preview-invitation: what the token invites the user to, or what became of its invitation.
     *
     * @throws ApiException
     */
    public function present(#[SensitiveParameter] string $token): PresentedInvitation;

    /**
     * POST /v1/me/accept-invitation: makes the user a member of the tenant and returns its id, or null when the token
     * no longer admits the user, which present() then explains.
     *
     * @throws ApiException
     */
    public function accept(#[SensitiveParameter] string $token): ?Ulid;
}
