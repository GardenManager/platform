<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Concurrency;

use Symfony\Component\HttpFoundation\Response;

/**
 * Changes a plant without a look at the version that the request expects.
 */
final readonly class CarelessPlantController
{
    public function __invoke(): Response
    {
        return new Response(status: 204);
    }
}
