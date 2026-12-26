<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\EffectivePermissions;
use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Application\View\PermissionSourceView;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(EffectivePermissions::class)]
final class EffectivePermissionsTest extends TestCase
{
    private Tenant $tenant;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-23 16:00:00+00:00');
        $this->tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $this->now), 'North plots', $this->now);
    }

    public function testAMemberWithoutARoleOnlyEntersTheTenant(): void
    {
        self::assertSame(['can_view_tenant' => ['member']], $this->of($this->member(), false));
    }

    public function testAnAdminOfTheOrganizationHoldsEveryPermissionAndAnOwnerAllButTheDeletion(): void
    {
        $owner = Membership::owner($this->tenant, Membership::newId(), Uuid::v4(), $this->now);

        $ofAnOwner = array_values(array_diff(TenantPermissionCatalog::PERMISSIONS, ['can_delete_tenant']));

        self::assertSame(array_fill_keys($ofAnOwner, ['owner']), $this->of($owner, false));
        self::assertSame(
            array_replace(array_fill_keys(TenantPermissionCatalog::PERMISSIONS, ['owner', 'organization-admin']), ['can_delete_tenant' => ['organization-admin']]),
            $this->of($owner, true),
        );
        self::assertSame(
            ['can_view_tenant' => ['organization-admin', 'member']] + array_fill_keys(TenantPermissionCatalog::PERMISSIONS, ['organization-admin']),
            $this->of($this->member(), true),
        );
    }

    public function testEachPermissionNamesEveryRoleThatGivesItAndTheGroupItComesThrough(): void
    {
        $member = $this->member();
        $group = Group::create($this->tenant, Group::newId(), 'Pruners', '', $this->now);
        $volunteers = Role::custom($this->tenant, Role::newId(), 'Volunteers', [RolePermission::ManageGroups, RolePermission::ViewAuditLog], $this->now);
        $empty = Role::custom($this->tenant, Role::newId(), 'Nothing yet', [], $this->now);
        $auditor = Role::default($this->tenant, Role::newId(), DefaultRole::Auditor, $this->now);

        self::assertSame(
            [
                'can_view_tenant' => ['member'],
                'can_view_members' => ['Volunteers'],
                'can_manage_groups' => ['Volunteers'],
                'can_view_audit_log' => ['Volunteers', 'auditor through Pruners'],
            ],
            $this->of($member, false, $this->assign($volunteers, $member), $this->assign($empty, $member), $this->assign($auditor, $group)),
        );
    }

    /**
     * @return array<string, list<string>> the sources of each permission
     */
    private function of(Membership $membership, bool $organizationAdmin, RoleAssignment ...$assignments): array
    {
        $sources = [];
        foreach (EffectivePermissions::of($membership, $organizationAdmin, array_values($assignments)) as $held) {
            $sources[$held->permission] = array_map(static function (PermissionSourceView $source): string {
                if (null === $source->role) {
                    return $source->type;
                }
                self::assertSame('role', $source->type);

                return ($source->role->role->name ?? $source->role->role->defaultRole) . (null === $source->role->groupName ? '' : ' through ' . $source->role->groupName);
            }, $held->sources);
        }

        return $sources;
    }

    private function member(): Membership
    {
        return Membership::member($this->tenant, Membership::newId(), Uuid::v4(), $this->now);
    }

    private function assign(Role $role, Membership|Group $assignee): RoleAssignment
    {
        return RoleAssignment::of($this->tenant, RoleAssignment::newId(), $role, $assignee, $this->now);
    }
}
