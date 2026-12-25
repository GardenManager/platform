<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\ChangeGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\ChangeGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RemoveGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveGroupMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\SyncClaimedGroupsCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncClaimedGroupsCommandHandler;
use GardenManager\Identity\Tenancy\Application\GroupMemberRemoval;
use GardenManager\Identity\Tenancy\Application\RoleAssignmentRemoval;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupFull;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupMemberNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryGroupMemberRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryGroupRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleAssignmentRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedGroupAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(CreateGroupCommandHandler::class)]
#[CoversClass(ChangeGroupCommandHandler::class)]
#[CoversClass(DeleteGroupCommandHandler::class)]
#[CoversClass(AddGroupMemberCommandHandler::class)]
#[CoversClass(RemoveGroupMemberCommandHandler::class)]
#[CoversClass(SyncClaimedGroupsCommandHandler::class)]
#[CoversClass(GroupMemberRemoval::class)]
final class GroupCommandHandlersTest extends TestCase
{
    private const string NOW = '2026-12-23 09:00:00+00:00';

    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private InMemoryGroupRepository $groups;
    private InMemoryGroupMemberRepository $members;
    private InMemoryRoleAssignmentRepository $assignments;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedGroupAccess $groupAccess;
    private RecordedPermissionAudit $audit;
    private Tenant $tenant;
    private Principal $actor;

    protected function setUp(): void
    {
        $this->tenants = new InMemoryTenantRepository();
        $this->memberships = new InMemoryMembershipRepository();
        $this->groups = new InMemoryGroupRepository();
        $this->members = new InMemoryGroupMemberRepository();
        $this->assignments = new InMemoryRoleAssignmentRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->groupAccess = new RecordedGroupAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->tenant = $this->addTenant();
        $this->actor = Principal::user(Uuid::v4());
    }

    public function testCreatesAGroupReportsItAndGrantsItsTenantAfterTheCommit(): void
    {
        $id = Group::newId();
        $this->create(new CreateGroupCommand($this->actor, $this->tenant->tenantId(), $id, ' Pruners ', ' In winter. '));

        $group = $this->groups->find($this->tenant->tenantId(), $id);
        self::assertNotNull($group);
        self::assertSame(['Pruners', 'In winter.', 0], [$group->name(), $group->description(), $group->memberCount()]);
        self::assertSame([['group.created', (string) $id]], $this->events->recorded());
        self::assertSame([sprintf('group:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant->tenantId(), $id)], $this->access->granted());
        self::assertSame([], $this->audit->recorded());
    }

    public function testTheNameOfAnotherGroupOfTheTenantIsRefusedAndThatOfAGroupOfAnotherTenantIsNot(): void
    {
        $this->addGroup('Pruners');
        $waterers = $this->addGroup('Waterers');
        $other = $this->addTenant();

        $this->assertRefused(GroupNameTaken::class, fn() => $this->create(new CreateGroupCommand($this->actor, $this->tenant->tenantId(), Group::newId(), ' Pruners ', '')));
        $this->assertRefused(GroupNameTaken::class, fn() => $this->change(new ChangeGroupCommand($this->actor, $this->tenant->tenantId(), $waterers->id(), $waterers->revision(), 'Pruners', null)));
        self::assertCount(2, $this->groups->all());
        self::assertSame('Waterers', $waterers->name());

        $this->create(new CreateGroupCommand($this->actor, $other->tenantId(), Group::newId(), 'Pruners', ''));
        self::assertCount(3, $this->groups->all());
    }

    public function testAChangeIsReportedAndAChangeToWhatTheGroupIsAlreadyIsNot(): void
    {
        $group = $this->addGroup('Pruners');

        $this->change(new ChangeGroupCommand($this->actor, $this->tenant->tenantId(), $group->id(), $group->revision(), ' Pruners ', ' '));
        self::assertSame([], $this->events->recorded());
        $this->change(new ChangeGroupCommand($this->actor, $this->tenant->tenantId(), $group->id(), $group->revision(), ' Orchard ', ' In winter. '));

        self::assertSame(['Orchard', 'In winter.'], [$group->name(), $group->description()]);
        self::assertSame([['group.changed', (string) $group->id()]], $this->events->recorded());
        self::assertSame([[], []], [$this->audit->recorded(), $this->access->granted()]);
    }

    public function testAMemberWhoJoinsIsReportedRecordedAndGrantedAndOneWhoIsInTheGroupIsOnlyGrantedAgain(): void
    {
        $group = $this->addGroup('Pruners');
        $user = $this->addMember();
        $command = new AddGroupMemberCommand($this->actor, $this->tenant->tenantId(), $group->id(), $user);

        $this->join($command);
        $this->join($command);

        self::assertCount(1, $this->members->all());
        self::assertSame([1, 2], [$group->memberCount(), $group->version()]);
        self::assertSame([['group.member-added', (string) $group->id()]], $this->events->recorded());
        self::assertSame([['grant', $this->tuple($group, $user)]], $this->audit->recorded());
        self::assertSame([$this->tuple($group, $user), $this->tuple($group, $user)], $this->access->granted());
    }

    public function testAMemberOfAClaimWhoIsAddedByHandIsRecordedAndGrantedAgainAndStaysAsOneAddedByHand(): void
    {
        $group = $this->addGroup('Pruners');
        $user = $this->addToGroup($group, GroupMemberOrigin::Claim);

        $this->join(new AddGroupMemberCommand($this->actor, $this->tenant->tenantId(), $group->id(), $user));

        self::assertSame([GroupMemberOrigin::Manual], $this->originsOf($group));
        self::assertSame([[], [['grant', $this->tuple($group, $user)]], [$this->tuple($group, $user)]], [$this->events->recorded(), $this->audit->recorded(), $this->access->granted()]);
        $this->follow($user);
        self::assertSame([GroupMemberOrigin::Manual], $this->originsOf($group));
    }

    public function testAMemberJoinsTheClaimedGroupsAndLeavesThoseThatTheClaimNoLongerNames(): void
    {
        [$pruners, $waterers, $growers] = [$this->addGroup('Pruners'), $this->addGroup('Waterers'), $this->addGroup('Growers')];
        $user = $this->addToGroup($pruners, GroupMemberOrigin::Claim);

        $this->follow($user, $waterers, $growers, $waterers);

        self::assertSame([[], [GroupMemberOrigin::Claim], [GroupMemberOrigin::Claim]], [$this->originsOf($pruners), $this->originsOf($waterers), $this->originsOf($growers)]);
        self::assertEqualsCanonicalizing([['group.member-removed', (string) $pruners->id()], ['group.member-added', (string) $waterers->id()], ['group.member-added', (string) $growers->id()]], $this->events->recorded());
        self::assertEqualsCanonicalizing([['revoke', $this->tuple($pruners, $user)], ['grant', $this->tuple($waterers, $user)], ['grant', $this->tuple($growers, $user)]], $this->audit->recorded());
        self::assertSame([$this->tuple($pruners, $user)], $this->access->revoked());
        self::assertEqualsCanonicalizing([$this->tuple($waterers, $user), $this->tuple($growers, $user)], $this->access->granted());

        $this->follow($user, $waterers, $growers);
        self::assertCount(3, $this->events->recorded(), 'A claim that names the same groups changes nothing.');
    }

    public function testAMemberAddedByHandStaysOneWithAndWithoutTheClaim(): void
    {
        $group = $this->addGroup('Pruners');
        $user = $this->addToGroup($group);

        $this->follow($user, $group);
        $this->follow($user);

        self::assertSame([GroupMemberOrigin::Manual], $this->originsOf($group));
        self::assertSame([[], [], [], []], [$this->events->recorded(), $this->audit->recorded(), $this->access->granted(), $this->access->revoked()]);
    }

    public function testTheClaimPutsNobodyWithoutAMembershipIntoAGroup(): void
    {
        $group = $this->addGroup('Pruners');

        $this->follow(Uuid::v4(), $group);

        self::assertSame([[], []], [$this->members->all(), $this->events->recorded()]);
    }

    public function testAFullGroupAndOneThatDoesNotExistKeepNobodyOutOfTheOthers(): void
    {
        [$full, $waterers] = [$this->addGroup('Pruners'), $this->addGroup('Waterers')];
        for ($member = 0; $member < Group::MAX_MEMBERS; ++$member) {
            $full->admit(GroupMember::newId(), Membership::member($this->tenant, Membership::newId(), Uuid::v4(), new DateTimeImmutable(self::NOW)), GroupMemberOrigin::Manual, new DateTimeImmutable(self::NOW));
        }
        $gone = Group::create($this->tenant, Group::newId(), 'Gone', '', new DateTimeImmutable(self::NOW));
        $user = $this->addMember();

        $this->follow($user, $full, $gone, $waterers);

        self::assertSame([['group.member-added', (string) $waterers->id()]], $this->events->recorded());
        self::assertSame([$this->tuple($waterers, $user)], $this->access->granted());
    }

    public function testATenantThatIsNotActiveKeepsItsGroups(): void
    {
        $group = $this->addGroup('Pruners');
        $user = $this->addToGroup($group, GroupMemberOrigin::Claim);
        $this->tenant->suspend(new DateTimeImmutable(self::NOW));

        $this->follow($user);

        self::assertSame([[GroupMemberOrigin::Claim], []], [$this->originsOf($group), $this->events->recorded()]);
    }

    public function testWhoIsNoMemberOfTheTenantAndTooManyMembersAreRefused(): void
    {
        $group = $this->addGroup('Pruners');
        $tenantId = $this->tenant->tenantId();
        $elsewhere = $this->addMember($this->addTenant());

        foreach ([$elsewhere, Uuid::v4()] as $stranger) {
            $this->assertRefused(MembershipNotFound::class, fn() => $this->join(new AddGroupMemberCommand($this->actor, $tenantId, $group->id(), $stranger)));
        }
        for ($members = 0; $members < Group::MAX_MEMBERS; ++$members) {
            $group->admit(GroupMember::newId(), Membership::member($this->tenant, Membership::newId(), Uuid::v4(), new DateTimeImmutable(self::NOW)), GroupMemberOrigin::Manual, new DateTimeImmutable(self::NOW));
        }
        $this->assertRefused(GroupFull::class, fn() => $this->join(new AddGroupMemberCommand($this->actor, $tenantId, $group->id(), $this->addMember())));
        self::assertSame([], $this->members->all());
    }

    public function testAMemberWhoLeavesIsReportedRecordedAndRevoked(): void
    {
        $group = $this->addGroup('Pruners');
        [$leaving, $staying] = [$this->addToGroup($group), $this->addToGroup($group)];

        $this->leave(new RemoveGroupMemberCommand($this->actor, $this->tenant->tenantId(), $group->id(), $leaving));

        self::assertSame([$staying], array_map(static fn(GroupMember $member): Uuid => $member->userId(), $this->members->all()));
        self::assertSame(1, $group->memberCount());
        self::assertSame([['group.member-removed', (string) $group->id()]], $this->events->recorded());
        self::assertSame([['revoke', $this->tuple($group, $leaving)]], $this->audit->recorded());
        self::assertSame([$this->tuple($group, $leaving)], $this->access->revoked());
    }

    public function testWhoIsNotInTheGroupCannotLeaveIt(): void
    {
        $group = $this->addGroup('Pruners');

        $this->assertRefused(GroupMemberNotFound::class, fn() => $this->leave(new RemoveGroupMemberCommand($this->actor, $this->tenant->tenantId(), $group->id(), $this->addMember())));
        self::assertSame(1, $group->version());
    }

    public function testAGroupWithMembersIsDeletedOnlyWhenTheCommandConfirmsIt(): void
    {
        $empty = $this->addGroup('Waterers');
        $group = $this->addGroup('Pruners');
        $users = [$this->addToGroup($group), $this->addToGroup($group)];

        $this->assertRefused(GroupInUse::class, fn() => $this->delete(new DeleteGroupCommand($this->actor, $this->tenant->tenantId(), $group->id(), false)));
        self::assertCount(2, $this->members->all());
        $this->delete(new DeleteGroupCommand($this->actor, $this->tenant->tenantId(), $empty->id(), false));
        $this->delete(new DeleteGroupCommand($this->actor, $this->tenant->tenantId(), $group->id(), true));

        self::assertSame([[], []], [$this->groups->all(), $this->members->all()]);
        self::assertSame([['group.deleted', (string) $empty->id()], ['group.deleted', (string) $group->id()]], $this->events->recorded());
        self::assertSame(array_map(fn(Uuid $user): array => ['revoke', $this->tuple($group, $user)], $users), $this->audit->recorded());
        self::assertSame([(string) $empty->id(), (string) $group->id()], $this->groupAccess->removed());
    }

    public function testAGroupThatHoldsARoleIsDeletedWithItsAssignmentsOnlyWhenTheCommandConfirmsIt(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $group = $this->addGroup('Pruners');
        $assignment = RoleAssignment::of($this->tenant, RoleAssignment::newId(), Role::default($this->tenant, Role::newId(), DefaultRole::Auditor, $now), $group, $now);
        $this->assignments->add($assignment);
        $tuple = TenancyTuples::of($assignment)->toString();

        $this->assertRefused(GroupInUse::class, fn() => $this->delete(new DeleteGroupCommand($this->actor, $this->tenant->tenantId(), $group->id(), false)));
        self::assertSame([[$group], [$assignment]], [$this->groups->all(), $this->assignments->all()]);
        $this->delete(new DeleteGroupCommand($this->actor, $this->tenant->tenantId(), $group->id(), true));

        self::assertSame([[], []], [$this->groups->all(), $this->assignments->all()]);
        self::assertSame([['role-assignment.deleted', (string) $assignment->id()], ['group.deleted', (string) $group->id()]], $this->events->recorded());
        self::assertSame([['revoke', $tuple]], $this->audit->recorded());
        self::assertSame([(string) $group->id(), $tuple], $this->groupAccess->removed());
    }

    public function testAGroupOfAnotherTenantIsNotFoundAndAnUnknownTenantHasNone(): void
    {
        $group = $this->addGroup('Pruners');
        $user = $this->addToGroup($group);
        $other = $this->addTenant();
        $id = $other->tenantId();
        $theirs = $this->addMember($other);

        $this->assertRefused(GroupNotFound::class, fn() => $this->change(new ChangeGroupCommand($this->actor, $id, $group->id(), $group->revision(), 'Taken over', null)));
        $this->assertRefused(GroupNotFound::class, fn() => $this->delete(new DeleteGroupCommand($this->actor, $id, $group->id(), true)));
        $this->assertRefused(GroupNotFound::class, fn() => $this->join(new AddGroupMemberCommand($this->actor, $id, $group->id(), $theirs)));
        $this->assertRefused(GroupNotFound::class, fn() => $this->leave(new RemoveGroupMemberCommand($this->actor, $id, $group->id(), $user)));
        $this->assertRefused(TenantNotFound::class, fn() => $this->create(new CreateGroupCommand($this->actor, Tenant::newId(), Group::newId(), 'Pruners', '')));
        self::assertSame(['Pruners', 1], [$group->name(), $group->memberCount()]);
    }

    /**
     * @param class-string $command
     */
    #[TestWith([CreateGroupCommand::class])]
    #[TestWith([ChangeGroupCommand::class])]
    #[TestWith([DeleteGroupCommand::class])]
    #[TestWith([AddGroupMemberCommand::class])]
    #[TestWith([RemoveGroupMemberCommand::class])]
    public function testThePrincipalNeedsToManageTheGroupsOfTheTenantByACheckThatReadsTheDatastore(string $command): void
    {
        $attributes = new ReflectionClass($command)->getAttributes(RequiresPermission::class);
        self::assertCount(1, $attributes);
        $permission = $attributes[0]->newInstance();

        self::assertSame(['can_manage_groups', 'tenantId', true], [$permission->permission, $permission->objectProperty(), $permission->accessChange]);
    }

    /**
     * @param class-string<Throwable> $refusal
     * @param callable(): void        $command
     */
    private function assertRefused(string $refusal, callable $command): void
    {
        try {
            $command();
            self::fail('The command was not refused.');
        } catch (Throwable $exception) {
            self::assertInstanceOf($refusal, $exception);
        }
        self::assertSame([[], [], [], [], []], [$this->events->recorded(), $this->audit->recorded(), $this->access->granted(), $this->access->revoked(), $this->groupAccess->removed()]);
    }

    private function create(CreateGroupCommand $command): void
    {
        new CreateGroupCommandHandler($this->tenants, $this->groups, new MockClock(self::NOW), $this->events, $this->access)($command);
    }

    private function change(ChangeGroupCommand $command): void
    {
        new ChangeGroupCommandHandler($this->tenants, $this->groups, new MockClock(self::NOW), $this->events)($command);
    }

    private function delete(DeleteGroupCommand $command): void
    {
        new DeleteGroupCommandHandler($this->groups, $this->members, $this->assignments, new RoleAssignmentRemoval($this->assignments, $this->events, $this->audit), $this->events, $this->groupAccess, $this->audit)($command);
    }

    private function join(AddGroupMemberCommand $command): void
    {
        new AddGroupMemberCommandHandler($this->tenants, $this->memberships, $this->groups, $this->members, new MockClock(self::NOW), $this->events, $this->access, $this->audit)($command);
    }

    private function leave(RemoveGroupMemberCommand $command): void
    {
        new RemoveGroupMemberCommandHandler($this->groups, new GroupMemberRemoval($this->members, $this->events, $this->audit, new MockClock(self::NOW)), $this->access)($command);
    }

    private function follow(Uuid $user, Group ...$groups): void
    {
        new SyncClaimedGroupsCommandHandler($this->tenants, $this->memberships, $this->groups, $this->members, new GroupMemberRemoval($this->members, $this->events, $this->audit, new MockClock(self::NOW)), new MockClock(self::NOW), $this->events, $this->access, $this->audit, new NullLogger())(
            new SyncClaimedGroupsCommand(Principal::service('identity'), $this->tenant->tenantId(), $user, array_map(static fn(Group $group): Ulid => $group->id(), array_values($groups))),
        );
    }

    /**
     * @return list<GroupMemberOrigin>
     */
    private function originsOf(Group $group): array
    {
        return array_map(static fn(GroupMember $member): GroupMemberOrigin => $member->origin(), $this->members->ofGroup($group->tenantId(), $group->id()));
    }

    private function addTenant(): Tenant
    {
        $now = new DateTimeImmutable(self::NOW);
        $tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
        $this->tenants->add($tenant);

        return $tenant;
    }

    private function addMember(?Tenant $tenant = null): Uuid
    {
        $user = Uuid::v4();
        $this->memberships->add(Membership::member($tenant ?? $this->tenant, Membership::newId(), $user, new DateTimeImmutable(self::NOW)));

        return $user;
    }

    private function addGroup(string $name): Group
    {
        $group = Group::create($this->tenant, Group::newId(), $name, '', new DateTimeImmutable(self::NOW));
        $this->groups->add($group);

        return $group;
    }

    private function addToGroup(Group $group, GroupMemberOrigin $origin = GroupMemberOrigin::Manual): Uuid
    {
        $membership = $this->memberships->ofUser($this->tenant->tenantId(), $user = $this->addMember());
        self::assertNotNull($membership);
        $this->members->add($group->admit(GroupMember::newId(), $membership, $origin, new DateTimeImmutable(self::NOW)));

        return $user;
    }

    private function tuple(Group $group, Uuid $user): string
    {
        return sprintf('group:%s/%s#member@user:%s', $group->tenantId(), $group->id(), $user->toRfc4122());
    }
}
