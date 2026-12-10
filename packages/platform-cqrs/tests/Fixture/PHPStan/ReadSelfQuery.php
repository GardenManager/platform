<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

#[NoPermissionRequired(reason: 'Reads the principal itself.')]
final readonly class ReadSelfQuery implements Query
{
    public function __construct(public Principal $principal) {}
}
