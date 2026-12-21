<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use RuntimeException;

final class AuthorizationStoreUnavailable extends RuntimeException implements TransientFailure
{
    public function __construct(OpenFgaUnavailable $unavailable)
    {
        parent::__construct(sprintf('OpenFGA did not answer the projector of identity: %s', $unavailable->getMessage()), 0, $unavailable);
    }
}
