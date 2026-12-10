<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Application\Command;

use Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository;

final readonly class PlantCommandHandler
{
    public function __construct(
        private DoctrinePlantRepository $repository,
    ) {}
}
