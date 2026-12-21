<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Membership;

use GardenManager\Platform\Authz\Membership\CheckedTenantMembership;
use GardenManager\Platform\Authz\Tests\Fixture\RecordingPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CheckedTenantMembership::class)]
final class CheckedTenantMembershipTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAdmitsAUserWhoMayViewTheTenant(bool $granted): void
    {
        $user = Principal::user(Uuid::v4());
        $tenant = new Ulid();
        $checker = new RecordingPermissionChecker($granted);

        self::assertSame($granted, new CheckedTenantMembership(self::current($user), $checker)->admits($tenant));
        self::assertSame([[(string) $user, 'can_view_tenant', 'tenant:' . $tenant, false]], $checker->checks);
    }

    public function testARefusalNamesThePermissionItChecks(): void
    {
        self::assertSame('can_view_tenant', new CheckedTenantMembership(self::current(Principal::user(Uuid::v4())), new RecordingPermissionChecker(true))->permission());
    }

    public function testAdmitsNoServiceAndAsksNothing(): void
    {
        $checker = new RecordingPermissionChecker(true);

        self::assertFalse(new CheckedTenantMembership(self::current(Principal::service('identity')), $checker)->admits(new Ulid()));
        self::assertSame([], $checker->checks);
    }

    public function testAFailedCheckRefusesTheRequest(): void
    {
        $failing = new class implements PermissionChecker {
            public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
            {
                throw new RuntimeException('OpenFGA does not answer.');
            }
        };

        $this->expectExceptionMessageIsOrContains('OpenFGA does not answer.');
        new CheckedTenantMembership(self::current(Principal::user(Uuid::v4())), $failing)->admits(new Ulid());
    }

    private static function current(Principal $principal): CurrentPrincipal
    {
        return new readonly class ($principal) implements CurrentPrincipal {
            public function __construct(
                private Principal $principal,
            ) {}

            public function get(): Principal
            {
                return $this->principal;
            }
        };
    }
}
