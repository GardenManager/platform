<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use Closure;
use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\RoleAssigner;
use GardenManager\Identity\Tenancy\Application\RoleAssignmentRemoval;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleAssignmentNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleFull;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryGroupRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleAssignmentRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedRoleAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(AssignRoleToMemberCommandHandler::class)]
#[CoversClass(AssignRoleToGroupCommandHandler::class)]
#[CoversClass(UnassignRoleFromMemberCommandHandler::class)]
#[CoversClass(UnassignRoleFromGroupCommandHandler::class)]
#[CoversClass(RoleAssigner::class)]
#[CoversClass(RoleAssignmentRemoval::class)]
final class RoleAssignmentCommandHandlersTest extends TestCase
{
    private const string NOW = '2026-12-23 16:00:00+00:00';

    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private InMemoryGroupRepository $groups;
    private InMemoryRoleRepository $roles;
    private InMemoryRoleAssignmentRepository $assignments;
    private RecordedTenancyEvents $events;
    private RecordedRoleAccess $access;
    private RecordedPermissionAudit $audit;
    private Tenant $tenant;
    private Role $role;
    private Principal $actor;

    protected function setUp(): void
    {
        $this->tenants = new InMemoryTenantRepository();
        $this->memberships = new InMemoryMembershipRepository();
        $this->groups = new InMemoryGroupRepository();
        $this->roles = new InMemoryRoleRepository();
        $this->assignments = new InMemoryRoleAssignmentRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedRoleAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->tenant = $this->addTenant();
        $this->role = $this->addRole($this->tenant);
        $this->actor = Principal::user(Uuid::v4());
    }

    public function testAssignsARoleToAMemberAndToAGroupAndTakesItBack(): void
    {
        $user = $this->addMember($this->tenant);
        $group = $this->addGroup($this->tenant);
        $tuples = [
            sprintf('%s#assignee@user:%s', $this->object(), $user->toRfc4122()),
            sprintf('%s#assignee@group:%s/%s#member', $this->object(), $this->tenant->tenantId(), $group),
        ];

        $this->toMember($user);
        $this->toGroup($group);

        $ids = array_map(static fn(RoleAssignment $assignment): string => (string) $assignment->id(), $this->assignments->all());
        self::assertCount(2, $ids);
        self::assertSame([['role-assignment.created', $ids[0]], ['role-assignment.created', $ids[1]]], $this->events->recorded());
        self::assertSame([['grant', $tuples[0]], ['grant', $tuples[1]]], $this->audit->recorded());
        self::assertSame([['assign', (string) $this->actor, [$tuples[0]]], ['assign', (string) $this->actor, [$tuples[1]]]], $this->access->recorded());

        $this->fromMember($user);
        $this->fromGroup($group);

        self::assertSame([], $this->assignments->all());
        self::assertSame([['role-assignment.deleted', $ids[0]], ['role-assignment.deleted', $ids[1]]], array_slice($this->events->recorded(), 2));
        self::assertSame([['revoke', $tuples[0]], ['revoke', $tuples[1]]], array_slice($this->audit->recorded(), 2));
        self::assertSame([['unassign', (string) $this->actor, [$tuples[0]]], ['unassign', (string) $this->actor, [$tuples[1]]]], array_slice($this->access->recorded(), 2));
    }

    public function testAnAssignmentThatExistsOnlyHasItsTupleWrittenAgain(): void
    {
        $user = $this->addMember($this->tenant);
        $this->toMember($user);
        $this->toMember($user);

        self::assertCount(1, $this->assignments->all());
        self::assertCount(1, $this->events->recorded());
        self::assertCount(1, $this->audit->recorded());
        self::assertCount(2, $this->access->recorded());
    }

    public function testWhoAssignsRolesMayAssignOneToThemselves(): void
    {
        $user = $this->addMember($this->tenant);
        $this->actor = Principal::user($user);
        $this->toMember($user);

        self::assertCount(1, $this->assignments->all());
    }

    public function testAFullRoleTakesNoOtherAssigneeAndKeepsThoseItHas(): void
    {
        $user = $this->addMember($this->tenant);
        $this->assignments = new InMemoryRoleAssignmentRepository(new RoleAssignees(600, RoleAssignment::MAX_PER_ROLE - 601));
        $this->toMember($user);

        $this->assignments = new InMemoryRoleAssignmentRepository(new RoleAssignees(600, RoleAssignment::MAX_PER_ROLE - 600));
        $this->assertRefused(RoleFull::class, fn() => $this->toMember($user));
        $this->assertRefused(RoleFull::class, fn() => $this->toGroup($this->addGroup($this->tenant)));
        self::assertSame([], $this->assignments->all());
    }

    public function testOnlyAMemberAndAGroupOfTheTenantOfTheRoleGetIt(): void
    {
        $other = $this->addTenant();
        $theirMember = $this->addMember($other);
        $theirGroup = $this->addGroup($other);
        $theirRole = $this->addRole($other);
        $user = $this->addMember($this->tenant);
        $group = $this->addGroup($this->tenant);

        $this->assertRefused(MembershipNotFound::class, fn() => $this->toMember($theirMember));
        $this->assertRefused(GroupNotFound::class, fn() => $this->toGroup($theirGroup));
        $this->assertRefused(RoleNotFound::class, fn() => $this->toMember($user, $theirRole));
        $this->assertRefused(RoleNotFound::class, fn() => $this->toGroup($group, $theirRole));
        self::assertSame([], $this->assignments->all());
    }

    public function testARoleThatIsNotAssignedIsNotTakenBack(): void
    {
        $this->assertRefused(RoleAssignmentNotFound::class, fn() => $this->fromMember($this->addMember($this->tenant)));
        $this->assertRefused(RoleAssignmentNotFound::class, fn() => $this->fromGroup($this->addGroup($this->tenant)));
        $this->assertRefused(RoleNotFound::class, fn() => $this->fromMember($this->addMember($this->tenant), $this->addRole($this->addTenant())));
        $this->assertRefused(RoleNotFound::class, fn() => $this->fromGroup($this->addGroup($this->tenant), $this->addRole($this->addTenant())));
    }

    private function toMember(Uuid $user, ?Role $role = null): void
    {
        new AssignRoleToMemberCommandHandler($this->tenants, $this->memberships, $this->roles, $this->assignments, $this->assigner())(new AssignRoleToMemberCommand($this->actor, $this->tenant->tenantId(), ($role ?? $this->role)->id(), $user));
    }

    private function toGroup(Ulid $group, ?Role $role = null): void
    {
        new AssignRoleToGroupCommandHandler($this->tenants, $this->groups, $this->roles, $this->assignments, $this->assigner())(new AssignRoleToGroupCommand($this->actor, $this->tenant->tenantId(), ($role ?? $this->role)->id(), $group));
    }

    private function fromMember(Uuid $user, ?Role $role = null): void
    {
        new UnassignRoleFromMemberCommandHandler($this->roles, $this->assignments, $this->removal(), $this->access)(new UnassignRoleFromMemberCommand($this->actor, $this->tenant->tenantId(), ($role ?? $this->role)->id(), $user));
    }

    private function fromGroup(Ulid $group, ?Role $role = null): void
    {
        new UnassignRoleFromGroupCommandHandler($this->roles, $this->assignments, $this->removal(), $this->access)(new UnassignRoleFromGroupCommand($this->actor, $this->tenant->tenantId(), ($role ?? $this->role)->id(), $group));
    }

    private function assigner(): RoleAssigner
    {
        return new RoleAssigner($this->assignments, $this->events, $this->audit, $this->access, new MockClock(self::NOW));
    }

    private function removal(): RoleAssignmentRemoval
    {
        return new RoleAssignmentRemoval($this->assignments, $this->events, $this->audit);
    }

    private function object(): string
    {
        return sprintf('role:%s/%s', $this->tenant->tenantId(), $this->role->id());
    }

    private function addTenant(): Tenant
    {
        $now = new DateTimeImmutable(self::NOW);
        $tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
        $this->tenants->add($tenant);

        return $tenant;
    }

    private function addRole(Tenant $tenant): Role
    {
        $role = Role::custom($tenant, Role::newId(), 'Volunteers', [RolePermission::ManageMembers], new DateTimeImmutable(self::NOW));
        $this->roles->add($role);

        return $role;
    }

    private function addMember(Tenant $tenant): Uuid
    {
        $user = Uuid::v4();
        $this->memberships->add(Membership::member($tenant, Membership::newId(), $user, new DateTimeImmutable(self::NOW)));

        return $user;
    }

    private function addGroup(Tenant $tenant): Ulid
    {
        $group = Group::create($tenant, Group::newId(), 'Pruners', '', new DateTimeImmutable(self::NOW));
        $this->groups->add($group);

        return $group->id();
    }

    /**
     * @param class-string<Throwable> $problem
     * @param Closure(): void         $command
     */
    private function assertRefused(string $problem, Closure $command): void
    {
        $refused = null;
        try {
            $command();
        } catch (Throwable $refused) {
        }
        self::assertInstanceOf($problem, $refused);
    }
}
