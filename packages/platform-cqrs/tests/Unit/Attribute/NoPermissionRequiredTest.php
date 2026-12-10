<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Attribute;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NoPermissionRequired::class)]
final class NoPermissionRequiredTest extends TestCase
{
    public function testRefusesABlankReason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new NoPermissionRequired(" \t");
    }
}
