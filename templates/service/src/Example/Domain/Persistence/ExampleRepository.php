<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Domain\Persistence;

use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use Symfony\Component\Uid\Ulid;

interface ExampleRepository
{
    public function add(Example $example): void;

    /**
     * @throws ExampleNotFound
     */
    public function get(Ulid $tenantId, Ulid $id): Example;
}
