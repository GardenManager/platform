<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Testing;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;

/**
 * The command whose scope CommandFlush gives the changes of a test; never dispatched.
 */
#[NoPermissionRequired(reason: 'Never dispatched: it only gives the changes of a test the scope of a command.')]
final readonly class ScopeOfATest implements Command
{
    public function __construct(
        public Principal $principal,
    ) {}
}
