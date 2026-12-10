<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Infrastructure\Persistence;

use Fixture\Demo\Garden\Domain\Entity\Plant;

final class DoctrinePlantRepository
{
    public function add(Plant $plant): void {}
}
