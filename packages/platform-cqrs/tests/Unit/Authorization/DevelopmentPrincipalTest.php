<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DevelopmentPrincipal::class)]
final class DevelopmentPrincipalTest extends TestCase
{
    public function testIsAlwaysTheSameUser(): void
    {
        $principal = new DevelopmentPrincipal()->get();

        self::assertSame(PrincipalType::User, $principal->type);
        self::assertSame(DevelopmentPrincipal::ID, $principal->id);
        self::assertTrue($principal->equals(new DevelopmentPrincipal()->get()));
    }
}
