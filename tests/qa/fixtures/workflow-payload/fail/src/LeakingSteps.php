<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

#[ActivityInterface('leaking.')]
final readonly class LeakingSteps
{
    #[ActivityMethod('invite')]
    public function invite(Ulid $plantId, string $address): bool
    {
        return $plantId->uid === $address;
    }

    /**
     * @param list<Ulid> $plantIds
     */
    public function unnamed(array $plantIds): int
    {
        return count($plantIds);
    }

    #[ActivityMethod('unmarked')]
    public function unmarked(UnmarkedInput $input): Ulid
    {
        return $input->plantId;
    }

    #[ActivityMethod('name')]
    public function nameOf(Ulid $plantId): ?string
    {
        return '' === $plantId->uid ? null : $plantId->uid;
    }
}
