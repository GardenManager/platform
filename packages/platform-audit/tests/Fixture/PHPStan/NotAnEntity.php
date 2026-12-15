<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\PHPStan;

use GardenManager\Platform\Audit\Attribute as Audit;

#[Audit\NotAudited(reason: 'A value object.')]
final class NotAnEntity
{
    #[Audit\Exclude]
    private string $code = '';
}
