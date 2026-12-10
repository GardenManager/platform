<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final readonly class ThrowingController
{
    public function __invoke(string $kind): Response
    {
        throw match ($kind) {
            'problem' => new PlantNotFound('Plant 7 does not exist.', ['plant' => 7]),
            default => new RuntimeException('Secret internals.'),
        };
    }
}
