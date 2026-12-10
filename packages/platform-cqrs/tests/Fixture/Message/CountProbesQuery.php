<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Message;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

/**
 * @implements Query<int>
 */
#[NoPermissionRequired(reason: 'Counts rows of a test table that holds no tenant data.')]
final readonly class CountProbesQuery implements Query
{
    public function __construct(
        public Principal $principal,
    ) {}
}
