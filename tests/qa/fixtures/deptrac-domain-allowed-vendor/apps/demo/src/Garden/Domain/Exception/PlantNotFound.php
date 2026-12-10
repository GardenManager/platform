<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

final class PlantNotFound extends ProblemException
{
    public function type(): string
    {
        return 'plant-not-found';
    }

    public function title(): string
    {
        return 'Plant not found';
    }

    public function status(): int
    {
        return 404;
    }
}
