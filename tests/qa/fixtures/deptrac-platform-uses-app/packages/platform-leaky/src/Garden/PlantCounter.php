<?php

declare(strict_types=1);

namespace Fixture\Platform\Leaky\Garden;

use Fixture\Demo\Garden\Domain\Entity\Plant;

final class PlantCounter
{
    public function count(Plant ...$plants): int
    {
        return \count($plants);
    }
}
