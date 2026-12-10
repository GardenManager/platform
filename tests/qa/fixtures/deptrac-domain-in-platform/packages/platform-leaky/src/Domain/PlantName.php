<?php

declare(strict_types=1);

namespace Fixture\Platform\Leaky\Domain;

final readonly class PlantName
{
    public function __construct(
        public string $value,
    ) {}
}
