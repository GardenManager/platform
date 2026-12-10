<?php

declare(strict_types=1);

namespace GardenManager\Identity\Example\Domain\Persistence;

use GardenManager\Identity\Example\Domain\Entity\Example;
use GardenManager\Identity\Example\Domain\Exception\ExampleNotFound;
use Symfony\Component\Uid\Ulid;

interface ExampleRepository
{
    public function add(Example $example): void;

    /**
     * @throws ExampleNotFound
     */
    public function get(Ulid $tenantId, Ulid $id): Example;
}
