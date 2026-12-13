<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

trait SweepsBlankly
{
    /**
     * @return iterable<Plant>
     */
    #[CrossTenant(reason: ' ')]
    public function sweep(): iterable
    {
        return [];
    }
}
