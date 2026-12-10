<?php

declare(strict_types=1);

namespace Fixture\Platform\Leaky\Naming;

use Fixture\Platform\Leaky\Domain\PlantName;

final class Namer
{
    public function name(string $value): PlantName
    {
        return new PlantName($value);
    }
}
