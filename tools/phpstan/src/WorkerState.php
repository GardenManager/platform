<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class WorkerState
{
    public function __construct(public string $reason) {}
}
