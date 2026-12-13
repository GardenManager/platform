<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Ulid;

abstract class PlantFinder
{
    /**
     * @return iterable<Plant>
     */
    public function findAll(): iterable
    {
        return [];
    }

    /**
     * @return iterable<Plant>
     */
    public function findIn(Ulid $tenantId): iterable
    {
        return [new Plant($tenantId)];
    }

    protected function query(): string
    {
        return '';
    }
}
