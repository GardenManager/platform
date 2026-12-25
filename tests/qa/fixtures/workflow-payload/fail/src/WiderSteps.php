<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;

final readonly class WiderSteps implements WateringContract
{
    public function water(Ulid|string $plantId): bool
    {
        return is_string($plantId);
    }
}
