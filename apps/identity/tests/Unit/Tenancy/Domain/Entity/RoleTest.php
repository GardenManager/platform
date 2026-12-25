<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Entity;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleLocked;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleChange;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Role::class)]
#[CoversClass(DefaultRole::class)]
#[CoversClass(RolePermission::class)]
#[CoversClass(RoleChange::class)]
final class RoleTest extends TestCase
{
    private DateTimeImmutable $created;
    private DateTimeImmutable $later;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->created = new DateTimeImmutable('2026-12-22 09:00:00+00:00');
        $this->later = $this->created->modify('+1 hour');
        $this->tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $this->created), 'North plots', $this->created);
    }

    public function testTheDefaultRolesHoldTheirPermissionsAndHaveNoName(): void
    {
        $permissions = [];
        foreach (DefaultRole::cases() as $default) {
            $role = Role::default($this->tenant, Role::newId(), $default, $this->created);
            self::assertSame([$default, null, 1], [$role->defaultRole(), $role->name(), $role->version()]);
            $permissions[$default->value] = array_column($role->permissions(), 'value');
        }

        self::assertSame([
            'administrator' => ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'],
            'auditor' => ['can_view_audit_log'],
        ], $permissions);
    }

    public function testADefaultRoleCanBeNeitherRenamedNorGivenOtherPermissionsNorDeleted(): void
    {
        $role = Role::default($this->tenant, Role::newId(), DefaultRole::Auditor, $this->created);
        $refused = 0;
        foreach ([
            fn(): RoleChange => $role->change('Reviewers', null, $this->later),
            fn(): RoleChange => $role->change(null, [RolePermission::ManageRoles], $this->later),
            fn(): RoleChange => $role->change(null, null, $this->later),
            $role->assertUnlocked(...),
        ] as $attempt) {
            try {
                $attempt();
            } catch (RoleLocked) {
                ++$refused;
            }
        }

        self::assertSame(4, $refused);
        self::assertSame([null, [RolePermission::ViewAuditLog], 1], [$role->name(), $role->permissions(), $role->version()]);
    }

    public function testARoleOfTheTenantHoldsEachPermissionOnceInTheOrderOfTheCatalog(): void
    {
        $role = $this->volunteers(RolePermission::ViewAuditLog, RolePermission::ManageMembers, RolePermission::ViewAuditLog);

        self::assertSame(['Volunteers', null, 1], [$role->name(), $role->defaultRole(), $role->version()]);
        self::assertSame([RolePermission::ManageMembers, RolePermission::ViewAuditLog], $role->permissions());
        self::assertTrue($this->tenant->tenantId()->equals($role->tenantId()));
    }

    public function testAChangeOfThePermissionsTellsWhatTheRoleGainedAndLost(): void
    {
        $role = $this->volunteers(RolePermission::ManageMembers, RolePermission::ManageGroups);

        $change = $role->change(null, [RolePermission::ViewAuditLog, RolePermission::ManageGroups], $this->later);

        self::assertEquals(new RoleChange(true, [RolePermission::ViewAuditLog], [RolePermission::ManageMembers]), $change);
        self::assertSame([RolePermission::ManageGroups, RolePermission::ViewAuditLog], $role->permissions());
        self::assertSame(['Volunteers', 2], [$role->name(), $role->version()]);
        self::assertEquals([$this->created, $this->later], [$role->createdAt(), $role->updatedAt()]);
    }

    public function testANewNameAloneGivesAndTakesNoPermission(): void
    {
        $role = $this->volunteers(RolePermission::ManageMembers);

        self::assertEquals(new RoleChange(true, [], []), $role->change('Helpers', null, $this->later));
        self::assertSame(['Helpers', [RolePermission::ManageMembers], 2], [$role->name(), $role->permissions(), $role->version()]);
    }

    public function testARoleMayLoseItsLastPermission(): void
    {
        $role = $this->volunteers(RolePermission::ManageMembers);

        self::assertEquals(new RoleChange(true, [], [RolePermission::ManageMembers]), $role->change(null, [], $this->later));
        self::assertSame([], $role->permissions());
    }

    public function testAChangeToWhatTheRoleIsAlreadyLeavesItsVersion(): void
    {
        $role = $this->volunteers(RolePermission::ManageMembers, RolePermission::ViewAuditLog);

        self::assertEquals(new RoleChange(false, [], []), $role->change('Volunteers', [RolePermission::ViewAuditLog, RolePermission::ManageMembers], $this->later));
        self::assertEquals(new RoleChange(false, [], []), $role->change(null, null, $this->later));
        self::assertSame(1, $role->version());
        self::assertEquals($this->created, $role->updatedAt());
    }

    private function volunteers(RolePermission ...$permissions): Role
    {
        return Role::custom($this->tenant, Role::newId(), 'Volunteers', array_values($permissions), $this->created);
    }
}
