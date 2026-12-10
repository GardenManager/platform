<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use Symfony\Component\Uid\Uuid;

/**
 * Acts as one fixed development user on every request. The container refuses it outside dev and test.
 */
final readonly class DevelopmentPrincipal implements CurrentPrincipal
{
    public const string ID = '6d3b1c1e-2f4a-5b6c-8d7e-9f0a1b2c3d4e';

    public function get(): Principal
    {
        return Principal::user(Uuid::fromString(self::ID));
    }
}
