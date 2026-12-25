<?php

declare(strict_types=1);

namespace Temporal\Activity;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class ActivityMethod
{
    public function __construct(public string $name = '') {}
}
