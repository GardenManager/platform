<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

#[NoPermissionRequired(self::REASON)]
final readonly class ConstantReasonQuery implements Query
{
    private const string REASON = 'Lists public data.';

    public function __construct(public Principal $principal) {}
}
