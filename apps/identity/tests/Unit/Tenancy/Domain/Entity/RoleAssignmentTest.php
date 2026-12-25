<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Entity;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(RoleAssignment::class)]
final class RoleAssignmentTest extends TestCase
{
    public function testARoleIsAssignedToAMemberOrToAGroupAndNamesOnlyThatOne(): void
    {
        $tenant = self::tenant();
        $now = new DateTimeImmutable('2026-12-23 16:00:00+00:00');
        $role = Role::custom($tenant, Role::newId(), 'Volunteers', [], $now);
        $user = Uuid::v4();
        $group = Group::create($tenant, Group::newId(), 'Pruners', '', $now);

        $toMember = RoleAssignment::of($tenant, RoleAssignment::newId(), $role, Membership::member($tenant, Membership::newId(), $user, $now), $now);
        $toGroup = RoleAssignment::of($tenant, RoleAssignment::newId(), $role, $group, $now);

        self::assertSame([$user, null, $user], [$toMember->userId(), $toMember->group(), $toMember->assignee()]);
        self::assertSame([null, $group, $group->id()], [$toGroup->userId(), $toGroup->group(), $toGroup->assignee()]);
        self::assertSame([$role, $tenant->tenantId(), $now], [$toGroup->role(), $toGroup->tenantId(), $toGroup->createdAt()]);
        self::assertSame(1, $role->version(), 'An assignment is no change of the role.');
    }

    public function testNeitherARoleNorAnAssigneeOfAnotherTenantIsTaken(): void
    {
        $tenant = self::tenant();
        $other = self::tenant();
        $now = new DateTimeImmutable();
        $role = Role::custom($tenant, Role::newId(), 'Volunteers', [], $now);
        $theirs = Role::custom($other, Role::newId(), 'Volunteers', [], $now);
        $group = Group::create($tenant, Group::newId(), 'Pruners', '', $now);

        foreach ([[$theirs, $group], [$role, Group::create($other, Group::newId(), 'Pruners', '', $now)], [$role, Membership::member($other, Membership::newId(), Uuid::v4(), $now)]] as [$assigned, $assignee]) {
            try {
                RoleAssignment::of($tenant, RoleAssignment::newId(), $assigned, $assignee, $now);
                self::fail('A role or an assignee of another tenant was taken.');
            } catch (InvalidArgumentException $refused) {
                self::assertSame('A role is assigned to members and groups of its own tenant only.', $refused->getMessage());
            }
        }
    }

    private static function tenant(): Tenant
    {
        $now = new DateTimeImmutable();

        return Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
    }
}
