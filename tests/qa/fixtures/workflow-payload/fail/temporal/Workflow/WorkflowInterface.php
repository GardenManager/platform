<?php

declare(strict_types=1);

namespace Temporal\Workflow;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class WorkflowInterface
{
    public function __construct(public string $name = '') {}
}
