<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Attribute;

use Attribute;

/**
 * Leaves a property of an audited entity out of its audit events; a change of only such properties is not audited.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Exclude {}
