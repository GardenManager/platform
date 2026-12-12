<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

final readonly class CommandHandlerWithSystemRepository
{
    public function __construct(
        private SystemRepository $repository,
    ) {}

    public function __invoke(object $command): void
    {
        $this->repository->connection->fetchOne('SELECT 1');
    }
}
