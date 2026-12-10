<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use GardenManager\Platform\Cqrs\Exception\Unauthenticated;

/**
 * The principal on whose behalf the current request acts, for the messages that an API provider or processor dispatches.
 */
interface CurrentPrincipal
{
    /**
     * @throws Unauthenticated when the request carries no authenticated principal
     */
    public function get(): Principal;
}
