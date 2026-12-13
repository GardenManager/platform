<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

final readonly class SweepService
{
    #[CrossTenant(reason: 'A service is no repository.')]
    public function run(): void {}
}
