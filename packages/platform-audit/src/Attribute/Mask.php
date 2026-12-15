<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Attribute;

use Attribute;

/**
 * Records a property of an audited entity without its value: a value other than null is "[masked]" in the before and
 * after of its audit events, so they show that it was set or changed, but not to what.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Mask {}
