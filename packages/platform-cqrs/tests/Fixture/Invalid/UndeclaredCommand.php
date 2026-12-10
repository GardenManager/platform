<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Invalid;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;

final readonly class UndeclaredCommand implements Command
{
    public function __construct(
        public Principal $principal,
    ) {}
}
