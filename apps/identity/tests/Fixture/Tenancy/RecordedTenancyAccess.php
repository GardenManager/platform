<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The access a handler granted after the commit or revoked, each as the tuple it stands for, and that of a whole tenant as its
 * object; a sync is refused.
 */
final class RecordedTenancyAccess implements TenancyAccess
{
    /** @var list<string> */
    private array $granted = [];
    /** @var list<string> */
    private array $revoked = [];

    public function grantAfterCommit(Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember ...$rows): void
    {
        foreach ($rows as $row) {
            foreach ($row instanceof Role ? TenancyTuples::ofRole($row) : [TenancyTuples::of($row)] as $tuple) {
                $this->granted[] = $tuple->toString();
            }
        }
    }

    public function revokeNow(Membership|OrganizationAdmin|GroupMember|RoleAssignment ...$rows): void
    {
        foreach ($rows as $row) {
            $this->revoked[] = TenancyTuples::of($row)->toString();
        }
    }

    public function promoteAfterCommit(Membership $owner): void
    {
        $this->granted[] = TenancyTuples::of($owner)->toString();
    }

    public function demoteNow(Membership $member): void
    {
        foreach (TenancyTuples::ofOtherRoles($member) as $tuple) {
            $this->revoked[] = $tuple->toString();
        }
    }

    public function provisionTenant(Tenant $tenant): void
    {
        $this->granted[] = 'tenant:' . $tenant->tenantId();
    }

    public function removeTenantNow(Tenant $tenant): void
    {
        $this->revoked[] = 'tenant:' . $tenant->tenantId();
    }

    public function syncTenant(Ulid $tenantId): AccessRepair
    {
        throw new LogicException('A handler of the unit tests syncs no tenant.');
    }

    public function syncOrganization(Ulid $organizationId): AccessRepair
    {
        throw new LogicException('A handler of the unit tests syncs no organization.');
    }

    public function syncCell(Uuid $cellId): AccessRepair
    {
        throw new LogicException('A handler of the unit tests syncs no cell.');
    }

    /**
     * @return list<string>
     */
    public function granted(): array
    {
        return $this->granted;
    }

    /**
     * @return list<string>
     */
    public function revoked(): array
    {
        return $this->revoked;
    }
}
