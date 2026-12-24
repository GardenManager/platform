<?php

declare(strict_types=1);

namespace GardenManager\Web\Identity\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Identity\Application\View\CurrentUser;

/**
 * The API of the identity service, called with the access token of the signed-in user.
 */
interface IdentityApi
{
    /**
     * The user record of the signed-in user: GET /v1/me.
     *
     * @throws ApiException
     */
    public function me(): CurrentUser;

    /**
     * The login hook: POST /v1/me/session creates the user record or refreshes it from the access token.
     *
     * @throws ApiException
     */
    public function startSession(): CurrentUser;

    /**
     * Records the logout of the signed-in user in the audit log: DELETE /v1/me/session. No session of web ends by it.
     *
     * @throws ApiException
     */
    public function endSession(): void;
}
