<?php

declare(strict_types=1);

namespace GardenManager\Web\Identity\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Identity\Application\View\CurrentUser;
use SensitiveParameter;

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
     * The login hook: POST /v1/me/session creates the user record or updates it from the access token and records the
     * login in the audit log, so only a completed login calls it.
     *
     * @throws ApiException
     */
    public function startSession(): CurrentUser;

    /**
     * Updates the user record from a refreshed access token: PUT /v1/me/session. It records no login.
     *
     * @throws ApiException
     */
    public function renewSession(): CurrentUser;

    /**
     * Records the logout of the signed-in user in the audit log: DELETE /v1/me/session. No session of web ends by it.
     *
     * @throws ApiException
     */
    public function endSession(): void;

    /**
     * Records the logout of the user of the access token, whose session of web has ended already, in the audit log.
     *
     * @throws ApiException
     */
    public function endSessionOf(#[SensitiveParameter] string $accessToken): void;
}
