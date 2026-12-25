<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Policy;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnerRemovalNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnershipChangeNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnershipPolicy;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(OwnershipPolicy::class)]
final class OwnershipPolicyTest extends TestCase
{
    public function testOnlyAnOwnerOrAnAdminOfTheOrganizationRemovesAnOwnerOrChangesOwnersAndAnyoneRemovesAMember(): void
    {
        $now = new DateTimeImmutable('2026-12-23 09:00:00+00:00');
        [$parks, $other] = [Organization::create(Organization::newId(), 'Parks', $now), Organization::create(Organization::newId(), 'Hillside', $now)];
        $tenant = Tenants::active(Tenant::newId(), $parks, 'North plots', $now);
        $otherTenant = Tenants::active(Tenant::newId(), $other, 'Hill plots', $now);
        [$owner, $coOwner, $member, $admin, $otherAdmin, $otherOwner] = [Uuid::v4(), Uuid::v4(), Uuid::v4(), Uuid::v4(), Uuid::v4(), Uuid::v4()];
        $memberships = new InMemoryMembershipRepository();
        foreach ([Membership::owner($tenant, Membership::newId(), $owner, $now), Membership::owner($tenant, Membership::newId(), $coOwner, $now), Membership::member($tenant, Membership::newId(), $member, $now), Membership::owner($otherTenant, Membership::newId(), $otherOwner, $now)] as $membership) {
            $memberships->add($membership);
        }
        $admins = new InMemoryOrganizationAdminRepository();
        $admins->add(OrganizationAdmin::first($parks, OrganizationAdmin::newId(), $admin, $now));
        $admins->add(OrganizationAdmin::first($other, OrganizationAdmin::newId(), $otherAdmin, $now));
        $policy = new OwnershipPolicy($memberships, $admins);
        $allowed = static function (Uuid $remover, Uuid $user) use ($policy, $tenant): bool {
            try {
                $policy->assertMayRemove($remover, $tenant, $user);

                return true;
            } catch (OwnerRemovalNotAllowed) {
                return false;
            }
        };

        $changes = static function (Uuid $actor) use ($policy, $tenant): bool {
            try {
                return 2 === count($policy->lockForChange($actor, $tenant));
            } catch (OwnershipChangeNotAllowed) {
                return false;
            }
        };

        self::assertSame([true, true, true, false, false, false], array_map($changes, [$owner, $coOwner, $admin, $member, $otherAdmin, $otherOwner]));
        self::assertSame([true, true, true], array_map(static fn(Uuid $remover): bool => $allowed($remover, $owner), [$owner, $coOwner, $admin]));
        self::assertSame([false, false, false], array_map(static fn(Uuid $remover): bool => $allowed($remover, $owner), [$member, $otherAdmin, $otherOwner]));
        self::assertSame([true, true], array_map(static fn(Uuid $user): bool => $allowed($member, $user), [$member, Uuid::v4()]));
    }
}
