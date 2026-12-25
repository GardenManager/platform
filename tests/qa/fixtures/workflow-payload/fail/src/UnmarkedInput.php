<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;

final readonly class UnmarkedInput
{
    public function __construct(public Ulid $plantId) {}
}
