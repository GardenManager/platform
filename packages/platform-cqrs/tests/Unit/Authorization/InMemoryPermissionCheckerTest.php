<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(InMemoryPermissionChecker::class)]
final class InMemoryPermissionCheckerTest extends TestCase
{
    public function testAllowsExactlyWhatWasGranted(): void
    {
        $checker = new InMemoryPermissionChecker();
        $tenant = new ObjectReference('tenant', new Ulid());
        $other = new ObjectReference('tenant', new Ulid());
        $checker->grant(Principal::service('identity'), 'can_manage_members', $tenant);

        self::assertTrue($checker->isGranted(Principal::service('identity'), 'can_manage_members', $tenant));
        self::assertFalse($checker->isGranted(Principal::service('identity'), 'can_manage_groups', $tenant));
        self::assertFalse($checker->isGranted(Principal::service('identity'), 'can_manage_members', $other));
        self::assertFalse($checker->isGranted(Principal::service('audit'), 'can_manage_members', $tenant));
    }
}
