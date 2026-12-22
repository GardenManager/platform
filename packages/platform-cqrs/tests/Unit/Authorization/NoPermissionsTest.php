<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\NoPermissions;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(NoPermissions::class)]
final class NoPermissionsTest extends TestCase
{
    public function testNobodyHoldsAPermission(): void
    {
        $tenant = new ObjectReference('tenant', new Ulid());

        self::assertFalse(new NoPermissions()->isGranted(Principal::service('notification'), 'can_view_tenant', $tenant, false));
        self::assertFalse(new NoPermissions()->isGranted(Principal::service('notification'), 'can_view_tenant', $tenant, true));
    }
}
