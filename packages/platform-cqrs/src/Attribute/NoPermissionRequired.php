<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Attribute;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class NoPermissionRequired
{
    public function __construct(
        public string $reason,
    ) {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('NoPermissionRequired needs a reason.');
        }
    }
}
