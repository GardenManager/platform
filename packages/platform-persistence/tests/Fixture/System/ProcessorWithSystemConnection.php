<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

/**
 * Stands in for an API Platform processor, which the tag makes one.
 */
final readonly class ProcessorWithSystemConnection
{
    public function __construct(
        private SystemRepository $repository,
    ) {}

    public function process(): mixed
    {
        return $this->repository->connection->fetchOne('SELECT 1');
    }
}
