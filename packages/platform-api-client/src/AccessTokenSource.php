<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient;

/**
 * The access token the calls to the service APIs carry: in the web application the signed-in user's, in a service
 * one of its own client.
 */
interface AccessTokenSource
{
    /**
     * The access token, or null when there is none and a call goes without one.
     */
    public function accessToken(): ?string;
}
