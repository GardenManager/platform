<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture;

use DomainException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;

final readonly class ThrowingController
{
    public function __invoke(string $kind): Response
    {
        throw match ($kind) {
            'problem' => new PlantNotFound('Plant 7 does not exist.', ['plant' => 7]),
            'serializer' => new NotEncodableValueException('Syntax error'),
            'conflict' => new DomainException('Plant 7 moved.'),
            default => new RuntimeException('Secret internals.'),
        };
    }
}
