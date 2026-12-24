<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Attribute;

/**
 * Registers an EventHandler for the events of a type, and repeated for those of several; a type has at most one handler.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsEventHandler
{
    public function __construct(public string $type) {}
}
