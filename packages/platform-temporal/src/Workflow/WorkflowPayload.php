<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Workflow;

use Attribute;

/**
 * Marks a class that a workflow or an activity takes or returns, for more than single arguments can say. The history
 * keeps it in clear text, so make stan lets it hold ids, enums, integers, booleans, times and other such classes only.
 * The history also keeps its name: renaming the class breaks the workflows that are still running.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class WorkflowPayload {}
