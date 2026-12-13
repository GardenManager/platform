<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Ulid;

interface PlantLookup
{
    public function findOne(Ulid $id): ?Plant;

    public function findIn(Ulid $tenantId, Ulid $id): ?Plant;
}
