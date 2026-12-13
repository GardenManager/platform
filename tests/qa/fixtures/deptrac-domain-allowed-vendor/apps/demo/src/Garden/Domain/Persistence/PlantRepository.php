<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Persistence;

use Fixture\Demo\Garden\Domain\Entity\Plant;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;

interface PlantRepository
{
    public function get(Ulid $tenantId, Ulid $id): Plant;

    /**
     * @return iterable<Plant>
     */
    #[CrossTenant(reason: 'The watering sweep visits every tenant.')]
    public function due(): iterable;
}
