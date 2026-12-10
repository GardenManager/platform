<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use GardenManager\Platform\Cqrs\Exception\Unauthenticated;

/**
 * The current principal of an application without an authenticator: no request is authenticated.
 */
final readonly class NoAuthentication implements CurrentPrincipal
{
    public function get(): Principal
    {
        throw new Unauthenticated('This service authenticates no request yet.');
    }
}
