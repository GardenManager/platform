<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

/**
 * The principal on whose behalf the current work runs, as a log line names it.
 */
interface PrincipalIdSource
{
    /**
     * The principal id, a UUID, or null when nothing is authenticated.
     */
    public function principalId(): ?string;
}
