<?php

declare(strict_types=1);

namespace GardenManager\Audit\Example\Domain\Persistence;

use GardenManager\Audit\Example\Domain\Entity\Example;
use GardenManager\Audit\Example\Domain\Exception\ExampleNotFound;
use Symfony\Component\Uid\Ulid;

interface ExampleRepository
{
    public function add(Example $example): void;

    /**
     * @throws ExampleNotFound
     */
    public function get(Ulid $tenantId, Ulid $id): Example;
}
