<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

trait FindsEverything
{
    /**
     * @return iterable<Plant>
     */
    public function everything(): iterable
    {
        return [];
    }

    /**
     * @return iterable<Plant>
     */
    #[CrossTenant(reason: 'The deletion sweep visits every tenant.')]
    public function sweep(): iterable
    {
        return [];
    }
}
