<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * A problem with a further member and the time of the next attempt.
 */
final class PlantLimitReached extends ProblemException
{
    public function type(): string
    {
        return 'plant-limit-reached';
    }

    public function title(): string
    {
        return 'Plant limit reached';
    }

    public function status(): int
    {
        return 429;
    }

    public function extensions(): array
    {
        return ['plantId' => '7'];
    }

    public function extensionSchema(): array
    {
        return ['plantId' => ['type' => 'string']];
    }

    public function retryAfter(): int
    {
        return 60;
    }
}
