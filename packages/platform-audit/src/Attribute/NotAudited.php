<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Declares that the changes of a Doctrine entity are not audited, and why.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class NotAudited
{
    public function __construct(
        public string $reason,
    ) {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('NotAudited needs a reason.');
        }
    }
}
