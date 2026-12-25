<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Workflow;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class WorkflowPayload {}
