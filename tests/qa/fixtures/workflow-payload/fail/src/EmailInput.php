<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Temporal\Workflow\WorkflowPayload;
use Symfony\Component\Uid\Ulid;

#[WorkflowPayload]
final readonly class EmailInput
{
    public function __construct(
        public Ulid $plantId,
        public string $email,
    ) {}
}
