<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\DenyingPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(DenyingPermissionChecker::class)]
final class DenyingPermissionCheckerTest extends TestCase
{
    public function testDeniesEveryPermission(): void
    {
        $checker = new DenyingPermissionChecker();

        self::assertFalse($checker->isGranted(Principal::service('identity'), 'can_view_tenant', new ObjectReference('tenant', new Ulid())));
    }
}
