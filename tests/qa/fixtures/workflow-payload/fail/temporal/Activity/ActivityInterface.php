<?php

declare(strict_types=1);

namespace Temporal\Activity;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class ActivityInterface
{
    public function __construct(public readonly string $name = '') {}
}
