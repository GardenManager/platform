<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;

final readonly class ValveSteps implements ValveContract
{
    public function turn(Ulid $valveId): bool
    {
        return '' !== $this->label($valveId->uid);
    }

    public function label(string $valve): string
    {
        return 'Valve ' . $valve;
    }
}
