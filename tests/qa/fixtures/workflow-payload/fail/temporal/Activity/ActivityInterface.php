<?php

declare(strict_types=1);

namespace Temporal\Activity;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ActivityInterface
{
    public function __construct(public string $name = '') {}
}
