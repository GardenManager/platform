<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;

#[TenantLess(reason: 'The catalogue of plant species belongs to no tenant.')]
final class SpeciesRepository extends PlantFinder
{
    use FindsEverything;
}
