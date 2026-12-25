<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Entity;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupFull;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Group::class)]
#[CoversClass(GroupMember::class)]
final class GroupTest extends TestCase
{
    private DateTimeImmutable $created;
    private DateTimeImmutable $later;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->created = new DateTimeImmutable('2026-12-23 09:00:00+00:00');
        $this->later = new DateTimeImmutable('2026-12-23 10:00:00+00:00');
        $this->tenant = $this->tenant();
    }

    public function testANewGroupHasNoMembersAndTheFirstVersion(): void
    {
        $id = Group::newId();
        $group = Group::create($this->tenant, $id, 'Pruners', 'In winter.', $this->created);

        self::assertSame([$id, $this->tenant->tenantId(), 'Pruners', 'In winter.', 0, 1], [$group->id(), $group->tenantId(), $group->name(), $group->description(), $group->memberCount(), $group->version()]);
        self::assertSame([$this->created, $this->created], [$group->createdAt(), $group->updatedAt()]);
    }

    public function testAChangeGivesANewVersionAndAChangeToWhatTheGroupIsAlreadyDoesNot(): void
    {
        $group = $this->group();

        foreach ([[null, null], ['Pruners', null], ['Pruners', '']] as [$name, $description]) {
            self::assertFalse($group->change($name, $description, $this->later));
        }
        self::assertSame([1, $this->created], [$group->version(), $group->updatedAt()]);

        self::assertTrue($group->change(null, 'In winter.', $this->later));
        self::assertTrue($group->change('Orchard', null, $this->later));
        self::assertSame(['Orchard', 'In winter.', 3, $this->later], [$group->name(), $group->description(), $group->version(), $group->updatedAt()]);
    }

    public function testEachMemberWhoJoinsOrLeavesIsCountedAndGivesANewVersion(): void
    {
        $group = $this->group();
        $user = Uuid::v4();
        $id = GroupMember::newId();

        $member = $group->admit($id, Membership::member($this->tenant, Membership::newId(), $user, $this->created), GroupMemberOrigin::Manual, $this->later);

        self::assertSame([$id, $group, $user, $this->later], [$member->id(), $member->group(), $member->userId(), $member->createdAt()]);
        self::assertTrue($member->tenantId()->equals($this->tenant->tenantId()));
        self::assertSame([1, 2, $this->later], [$group->memberCount(), $group->version(), $group->updatedAt()]);
        $group->dismiss($this->later);
        self::assertSame([0, 3], [$group->memberCount(), $group->version()]);
    }

    public function testAMemberOfAClaimWhoIsAddedByHandStaysOneAddedByHand(): void
    {
        $group = $this->group();
        $member = $group->admit(GroupMember::newId(), Membership::member($this->tenant, Membership::newId(), Uuid::v4(), $this->created), GroupMemberOrigin::Claim, $this->later);
        self::assertSame(GroupMemberOrigin::Claim, $member->origin());

        self::assertTrue($member->keepByHand());
        self::assertFalse($member->keepByHand());

        self::assertSame(GroupMemberOrigin::Manual, $member->origin());
        self::assertSame(2, $group->version());
    }

    public function testAFullGroupTakesInNobodyUntilSomebodyLeaves(): void
    {
        $group = $this->group();
        for ($members = 0; $members < Group::MAX_MEMBERS; ++$members) {
            $this->admit($group);
        }

        try {
            $this->admit($group);
            self::fail('The full group took in a member.');
        } catch (GroupFull) {
            self::assertSame([Group::MAX_MEMBERS, Group::MAX_MEMBERS + 1], [$group->memberCount(), $group->version()]);
        }
        $group->dismiss($this->later);
        $this->admit($group);
        self::assertSame(Group::MAX_MEMBERS, $group->memberCount());
    }

    public function testAMembershipOfAnotherTenantIsRefusedAndNotCounted(): void
    {
        $group = $this->group();

        try {
            $group->admit(GroupMember::newId(), Membership::member($this->tenant(), Membership::newId(), Uuid::v4(), $this->created), GroupMemberOrigin::Manual, $this->later);
            self::fail('The group took in a member of another tenant.');
        } catch (InvalidArgumentException) {
            self::assertSame([0, 1], [$group->memberCount(), $group->version()]);
        }
    }

    private function admit(Group $group): void
    {
        $group->admit(GroupMember::newId(), Membership::member($this->tenant, Membership::newId(), Uuid::v4(), $this->created), GroupMemberOrigin::Manual, $this->later);
    }

    private function group(): Group
    {
        return Group::create($this->tenant, Group::newId(), 'Pruners', '', $this->created);
    }

    private function tenant(): Tenant
    {
        return Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $this->created), 'North plots', $this->created);
    }
}
