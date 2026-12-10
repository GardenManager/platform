<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

use Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository;

final class Plant
{
    public function save(DoctrinePlantRepository $repository): void
    {
        $repository->add($this);
    }
}
