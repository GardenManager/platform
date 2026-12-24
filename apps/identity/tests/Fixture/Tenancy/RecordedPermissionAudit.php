<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;

/**
 * The permissions a handler recorded as granted or revoked, each as the tuple of its membership, role or group.
 */
final class RecordedPermissionAudit implements PermissionAudit
{
    /** @var list<array{string, string}> */
    private array $recorded = [];

    public function granted(Membership $membership): void
    {
        $this->recorded[] = ['grant', TenancyTuples::of($membership)->toString()];
    }

    public function revoked(Membership $membership): void
    {
        $this->recorded[] = ['revoke', TenancyTuples::of($membership)->toString()];
    }

    public function grantedToRole(Role $role, array $permissions): void
    {
        foreach (TenancyTuples::rolePermissions($role->tenantId(), $role->id(), $permissions) as $tuple) {
            $this->recorded[] = ['grant', $tuple->toString()];
        }
    }

    public function revokedFromRole(Role $role, array $permissions): void
    {
        foreach (TenancyTuples::rolePermissions($role->tenantId(), $role->id(), $permissions) as $tuple) {
            $this->recorded[] = ['revoke', $tuple->toString()];
        }
    }

    public function assigned(RoleAssignment $assignment): void
    {
        $this->recorded[] = ['grant', TenancyTuples::of($assignment)->toString()];
    }

    public function unassigned(RoleAssignment $assignment): void
    {
        $this->recorded[] = ['revoke', TenancyTuples::of($assignment)->toString()];
    }

    public function joinedGroup(GroupMember $member): void
    {
        $this->recorded[] = ['grant', TenancyTuples::of($member)->toString()];
    }

    public function leftGroup(GroupMember $member): void
    {
        $this->recorded[] = ['revoke', TenancyTuples::of($member)->toString()];
    }

    public function organizationAdminGranted(OrganizationAdmin $admin): void
    {
        $this->recorded[] = ['grant', TenancyTuples::of($admin)->toString()];
    }

    public function organizationAdminRevoked(OrganizationAdmin $admin): void
    {
        $this->recorded[] = ['revoke', TenancyTuples::of($admin)->toString()];
    }

    public function cellOperatorGranted(CellBootstrap $cell): void
    {
        $this->recorded[] = ['grant', TenancyTuples::of($cell)->toString()];
    }

    /**
     * @return list<array{string, string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
