<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\ChangeRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\ChangeRoleCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateRoleCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\DeleteRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteRoleCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleLocked;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleAssignmentRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedRoleAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(CreateRoleCommandHandler::class)]
#[CoversClass(ChangeRoleCommandHandler::class)]
#[CoversClass(DeleteRoleCommandHandler::class)]
final class RoleCommandHandlersTest extends TestCase
{
    private const string NOW = '2026-12-22 09:00:00+00:00';

    private InMemoryTenantRepository $tenants;
    private InMemoryRoleRepository $roles;
    private InMemoryRoleAssignmentRepository $assignments;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedRoleAccess $roleAccess;
    private RecordedPermissionAudit $audit;
    private Tenant $tenant;
    private Principal $actor;

    protected function setUp(): void
    {
        $this->tenants = new InMemoryTenantRepository();
        $this->roles = new InMemoryRoleRepository();
        $this->assignments = new InMemoryRoleAssignmentRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->roleAccess = new RecordedRoleAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->tenant = $this->addTenant();
        $this->actor = Principal::user(Uuid::v4());
    }

    public function testCreatesARoleOfTheTenantReportsItAndGrantsItsPermissionsAfterTheCommit(): void
    {
        $id = Role::newId();

        $this->create(new CreateRoleCommand($this->actor, $this->tenant->tenantId(), $id, ' Volunteers ', ['can_view_audit_log', 'can_manage_members']));

        $role = $this->roles->find($this->tenant->tenantId(), $id);
        self::assertNotNull($role);
        self::assertSame(['Volunteers', null, [RolePermission::ManageMembers, RolePermission::ViewAuditLog]], [$role->name(), $role->defaultRole(), $role->permissions()]);
        self::assertEquals(new DateTimeImmutable(self::NOW), $role->createdAt());
        self::assertSame([['role.created', (string) $id]], $this->events->recorded());
        self::assertSame([
            sprintf('role:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant->tenantId(), $id),
            $this->tuple('can_manage_members', $id),
            $this->tuple('can_view_audit_log', $id),
        ], $this->access->granted());
        self::assertSame([['grant', $this->tuple('can_manage_members', $id)], ['grant', $this->tuple('can_view_audit_log', $id)]], $this->audit->recorded());
    }

    public function testTheNameOfAnotherRoleOfTheTenantIsRefusedAndThatOfARoleOfAnotherTenantIsNot(): void
    {
        $taken = $this->addRole('Volunteers');
        $other = $this->addTenant();

        $this->assertRefused(RoleNameTaken::class, fn() => $this->create(new CreateRoleCommand($this->actor, $this->tenant->tenantId(), Role::newId(), ' Volunteers ', [])));
        self::assertSame([$taken], $this->roles->all());

        $this->create(new CreateRoleCommand($this->actor, $other->tenantId(), Role::newId(), 'Volunteers', []));
        self::assertCount(2, $this->roles->all());
    }

    public function testAnUnknownTenantGetsNoRole(): void
    {
        $this->assertRefused(TenantNotFound::class, fn() => $this->create(new CreateRoleCommand($this->actor, Tenant::newId(), Role::newId(), 'Volunteers', [])));
        self::assertSame([], $this->roles->all());
    }

    public function testAChangeRevokesWhatTheRoleLostAndGrantsWhatItGainedAsThePrincipal(): void
    {
        $role = $this->addRole('Volunteers', RolePermission::ManageMembers, RolePermission::ManageGroups);

        $this->change(new ChangeRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), $role->version(), ' Helpers ', ['can_view_audit_log', 'can_manage_groups']));

        self::assertSame(['Helpers', [RolePermission::ManageGroups, RolePermission::ViewAuditLog]], [$role->name(), $role->permissions()]);
        self::assertSame([['role.changed', (string) $role->id()]], $this->events->recorded());
        self::assertSame([['revoke', $this->tuple('can_manage_members', $role->id())], ['grant', $this->tuple('can_view_audit_log', $role->id())]], $this->audit->recorded());
        self::assertSame([['grant', (string) $this->actor, ['can_view_audit_log']], ['revoke', (string) $this->actor, ['can_manage_members']]], $this->roleAccess->recorded());
    }

    public function testANewNameAloneIsReportedWithoutAPermission(): void
    {
        $role = $this->addRole('Volunteers', RolePermission::ManageMembers);

        $this->change(new ChangeRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), $role->version(), 'Helpers', null));

        self::assertSame([['role.changed', (string) $role->id()]], $this->events->recorded());
        self::assertSame([[], []], [$this->audit->recorded(), $this->roleAccess->recorded()]);
    }

    public function testAChangeToWhatTheRoleIsAlreadyReportsNothing(): void
    {
        $role = $this->addRole('Volunteers', RolePermission::ManageMembers);

        $this->change(new ChangeRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), $role->version(), 'Volunteers', ['can_manage_members']));

        self::assertSame([[], [], []], [$this->events->recorded(), $this->audit->recorded(), $this->roleAccess->recorded()]);
    }

    public function testARoleCannotTakeTheNameOfAnotherRoleOfTheTenant(): void
    {
        $this->addRole('Helpers');
        $role = $this->addRole('Volunteers');

        $this->assertRefused(RoleNameTaken::class, fn() => $this->change(new ChangeRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), $role->version(), 'Helpers', null)));
        self::assertSame('Volunteers', $role->name());
    }

    public function testDeletesARoleWithItsAccessAndRecordsTheRevocationOfEachPermission(): void
    {
        $role = $this->addRole('Volunteers', RolePermission::ManageMembers, RolePermission::ViewAuditLog);

        $this->delete(new DeleteRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), false));

        self::assertSame([], $this->roles->all());
        self::assertSame([['role.deleted', (string) $role->id()]], $this->events->recorded());
        self::assertSame([['revoke', $this->tuple('can_manage_members', $role->id())], ['revoke', $this->tuple('can_view_audit_log', $role->id())]], $this->audit->recorded());
        self::assertSame([['remove', (string) $this->actor, ['can_manage_members', 'can_view_audit_log']]], $this->roleAccess->recorded());
    }

    public function testARoleInUseIsDeletedWithItsAssignmentsOnlyWhenTheCommandConfirmsIt(): void
    {
        $role = $this->addRole('Volunteers', RolePermission::ManageMembers);
        $now = new DateTimeImmutable(self::NOW);
        $member = Membership::member($this->tenant, Membership::newId(), Uuid::v4(), $now);
        $group = Group::create($this->tenant, Group::newId(), 'Pruners', '', $now);
        $assignments = [RoleAssignment::of($this->tenant, RoleAssignment::newId(), $role, $member, $now), RoleAssignment::of($this->tenant, RoleAssignment::newId(), $role, $group, $now)];
        array_map($this->assignments->add(...), $assignments);

        $this->assertRefused(RoleInUse::class, fn() => $this->delete(new DeleteRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), false)));
        self::assertSame([[$role], $assignments], [$this->roles->all(), $this->assignments->all()]);

        $this->delete(new DeleteRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), true));
        self::assertSame([[], []], [$this->roles->all(), $this->assignments->all()]);
        self::assertSame([['role.deleted', (string) $role->id()]], $this->events->recorded(), 'The deletion of the role tells of its assignments.');
        self::assertSame([...array_map(static fn(RoleAssignment $assignment): array => ['revoke', TenancyTuples::of($assignment)->toString()], $assignments), ['revoke', $this->tuple('can_manage_members', $role->id())]], $this->audit->recorded());
    }

    public function testADefaultRoleIsNeitherChangedNorDeleted(): void
    {
        $role = Role::default($this->tenant, Role::newId(), DefaultRole::Administrator, new DateTimeImmutable(self::NOW));
        $this->roles->add($role);

        $this->assertRefused(RoleLocked::class, fn() => $this->change(new ChangeRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), $role->version(), null, ['can_view_audit_log'])));
        $this->assertRefused(RoleLocked::class, fn() => $this->delete(new DeleteRoleCommand($this->actor, $this->tenant->tenantId(), $role->id(), true)));
        self::assertSame([$role], $this->roles->all());
        self::assertSame(RolePermission::cases(), $role->permissions());
    }

    public function testARoleOfAnotherTenantIsNotFound(): void
    {
        $role = $this->addRole('Volunteers', RolePermission::ManageMembers);
        $other = $this->addTenant()->tenantId();

        $this->assertRefused(RoleNotFound::class, fn() => $this->change(new ChangeRoleCommand($this->actor, $other, $role->id(), $role->version(), 'Helpers', ['can_manage_roles'])));
        $this->assertRefused(RoleNotFound::class, fn() => $this->delete(new DeleteRoleCommand($this->actor, $other, $role->id(), true)));
        self::assertSame(['Volunteers', [RolePermission::ManageMembers]], [$role->name(), $role->permissions()]);
    }

    /**
     * @param class-string $command
     */
    #[TestWith([CreateRoleCommand::class])]
    #[TestWith([ChangeRoleCommand::class])]
    #[TestWith([DeleteRoleCommand::class])]
    public function testThePrincipalNeedsToManageTheRolesOfTheTenantByACheckThatReadsTheDatastore(string $command): void
    {
        $attributes = new ReflectionClass($command)->getAttributes(RequiresPermission::class);
        self::assertCount(1, $attributes);
        $permission = $attributes[0]->newInstance();

        self::assertSame(['can_manage_roles', 'tenantId', true], [$permission->permission, $permission->objectProperty(), $permission->accessChange]);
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
        self::assertSame([[], [], [], []], [$this->events->recorded(), $this->audit->recorded(), $this->access->granted(), $this->roleAccess->recorded()]);
    }

    private function create(CreateRoleCommand $command): void
    {
        new CreateRoleCommandHandler($this->tenants, $this->roles, new MockClock(self::NOW), $this->events, $this->access, $this->audit)($command);
    }

    private function change(ChangeRoleCommand $command): void
    {
        new ChangeRoleCommandHandler($this->tenants, $this->roles, new MockClock(self::NOW), $this->events, $this->roleAccess, $this->audit)($command);
    }

    private function delete(DeleteRoleCommand $command): void
    {
        new DeleteRoleCommandHandler($this->roles, $this->assignments, $this->events, $this->roleAccess, $this->audit)($command);
    }

    private function addTenant(): Tenant
    {
        $now = new DateTimeImmutable(self::NOW);
        $tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
        $this->tenants->add($tenant);

        return $tenant;
    }

    private function addRole(string $name, RolePermission ...$permissions): Role
    {
        $role = Role::custom($this->tenant, Role::newId(), $name, array_values($permissions), new DateTimeImmutable(self::NOW));
        $this->roles->add($role);

        return $role;
    }

    private function tuple(string $permission, Ulid $roleId): string
    {
        return sprintf('tenant:%1$s#%2$s@role:%1$s/%3$s#assignee', $this->tenant->tenantId(), $permission, $roleId);
    }
}
