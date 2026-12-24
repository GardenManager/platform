<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture;

use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Uuid;

/**
 * The user of every request of the tests.
 */
final readonly class FixedPrincipal implements CurrentPrincipal
{
    public function get(): Principal
    {
        return Principal::user(Uuid::fromString('6d3b1c1e-2f4a-5b6c-8d7e-9f0a1b2c3d4e'));
    }
}
