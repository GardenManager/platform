<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Attribute;

/**
 * Registers an EventHandler for the events of a type; a type has at most one handler.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsEventHandler
{
    public function __construct(public string $type) {}
}
