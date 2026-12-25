<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Temporal\Workflow\WorkflowPayload;
use Symfony\Component\Uid\Ulid;

#[WorkflowPayload]
final readonly class OpenInput
{
    public function __construct(public Ulid $plantId) {}

    public function getLabel(): string
    {
        return 'Plant ' . $this->plantId->uid;
    }
}
