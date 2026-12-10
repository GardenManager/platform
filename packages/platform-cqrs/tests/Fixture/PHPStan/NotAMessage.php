<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;

#[NoPermissionRequired(reason: 'Not a message at all.')]
final readonly class NotAMessage {}
