<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Entity;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Membership::class)]
final class MembershipTest extends TestCase
{
    public function testTheVersionGrowsWithEachChangeOfTheRoleAndNotWithARoleItHasAlready(): void
    {
        $now = new DateTimeImmutable('2026-12-23 22:00:00+00:00');
        $tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Parks', $now), 'North plots', $now);
        $membership = Membership::member($tenant, Membership::newId(), Uuid::v4(), $now);
        $seen = [];

        foreach ([MembershipRole::Member, MembershipRole::Owner, MembershipRole::Owner, MembershipRole::Member] as $role) {
            $changed = $membership->changeRole($role);
            $seen[] = [$changed, $membership->role(), $membership->version()];
        }

        self::assertSame([[false, MembershipRole::Member, 1], [true, MembershipRole::Owner, 2], [false, MembershipRole::Owner, 2], [true, MembershipRole::Member, 3]], $seen);
        self::assertSame(1, Membership::owner($tenant, Membership::newId(), Uuid::v4(), $now)->version());
    }
}
