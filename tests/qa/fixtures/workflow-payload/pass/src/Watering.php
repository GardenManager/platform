<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use DateTimeImmutable;
use GardenManager\Platform\Temporal\Workflow\WorkflowPayload;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;

#[WorkflowPayload]
final readonly class Watering
{
    public function __construct(
        public Ulid $plantId,
        public UuidV5 $gardenerId,
        public Season $season,
        public int $minutes,
        public bool $isManual,
        public DateTimeImmutable $at,
        public ?self $next = null,
    ) {}
}
