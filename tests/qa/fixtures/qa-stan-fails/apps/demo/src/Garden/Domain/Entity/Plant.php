<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

final readonly class Plant
{
    public function __construct(
        public string $name,
    ) {}

    public function label(): string
    {
        return $this->missingMethod();
    }
}
