<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Ulid;

interface PlantRepository
{
    public function add(Plant $plant): void;

    public function get(Ulid $tenantId, Ulid $id): Plant;
}
