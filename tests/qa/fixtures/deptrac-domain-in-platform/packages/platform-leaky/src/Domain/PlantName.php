<?php

declare(strict_types=1);

namespace Fixture\Platform\Leaky\Domain;

use Symfony\Component\String\UnicodeString;

final readonly class PlantName
{
    public function __construct(
        public UnicodeString $value,
    ) {}
}
