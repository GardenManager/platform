<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

use Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository;
use function Fixture\Demo\Garden\Infrastructure\Persistence\plant_table;

final class Plant
{
    public function save(DoctrinePlantRepository $repository): void
    {
        $repository->add($this);
    }

    public function table(): string
    {
        return plant_table();
    }
}
