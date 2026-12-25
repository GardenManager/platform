<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;
use Temporal\Activity\LocalActivityInterface;

#[LocalActivityInterface('local.')]
final readonly class LocalSteps
{
    public function addressOf(Ulid $plantId): string
    {
        return $plantId->uid;
    }
}
