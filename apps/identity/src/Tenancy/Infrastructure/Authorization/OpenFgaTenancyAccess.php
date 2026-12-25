<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use Doctrine\ORM\EntityManagerInterface;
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
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tuples of the Tenancy module in OpenFGA. A sync reads the tuples of its object before the rows, and holds the
 * locks of the rows until its transaction ends: a tuple it finds was written after the commit of its rows, and a
 * command that removes a row waits for the sync before it deletes the tuple. A revocation flushes the changes of the
 * command first, so that its transaction holds the locks of the rows before the tuples go.
 */
final readonly class OpenFgaTenancyAccess implements TenancyAccess
{
    public function __construct(
        private TupleStore $tuples,
        private AccessTupleWriter $writer,
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private RoleRepository $roles,
        private GroupRepository $groups,
        private GroupMemberRepository $groupMembers,
        private RoleAssignmentRepository $assignments,
        private OrganizationAdminRepository $organizationAdmins,
        private CellBootstrapRepository $cells,
        private EntityManagerInterface $entityManager,
        private GrantingTenants $granting,
    ) {}

    public function grantAfterCommit(Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember ...$rows): void
    {
        $grants = [];
        foreach ($rows as $row) {
            array_push($grants, ...($row instanceof Role ? TenancyTuples::ofRole($row) : [TenancyTuples::of($row)]));
        }
        $this->writer->writeAfterCommit($grants, fn(): array => array_merge(...array_map($this->standing(...), array_values($rows))));
    }

    public function revokeNow(Membership|OrganizationAdmin|GroupMember|RoleAssignment ...$rows): void
    {
        $tuples = [];
        foreach ($rows as $row) {
            array_push($tuples, TenancyTuples::of($row), ...($row instanceof Membership ? TenancyTuples::ofOtherRoles($row) : []));
        }
        $this->entityManager->flush();
        $this->tuples->write([], $tuples);
    }

    public function promoteAfterCommit(Membership $owner): void
    {
        $this->writer->writeAfterCommit([TenancyTuples::of($owner)], fn(): array => $this->standing($owner), replaced: TenancyTuples::ofOtherRoles($owner));
    }

    public function demoteNow(Membership $member): void
    {
        $this->entityManager->flush();
        if ($this->granting->has($member->tenantId())) {
            $this->tuples->write([TenancyTuples::of($member)]);
        }
        $this->tuples->write([], TenancyTuples::ofOtherRoles($member));
    }

    public function syncTenant(Ulid $tenantId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::tenant($tenantId));
        $tenant = $this->tenants->findForShare($tenantId);

        return match ($tenant?->status()) {
            TenantStatus::Provisioning => new AccessRepair(0, 0),
            TenantStatus::Active => $this->writer->repair($this->granted($tenant), $actual),
            TenantStatus::Failed, TenantStatus::Suspended, TenantStatus::Deleting, null => $this->writer->repair([], $actual),
        };
    }

    public function grantTenantNow(Tenant $tenant): void
    {
        $tenantId = $tenant->tenantId();
        $tuples = $this->granted($tenant);
        foreach ($this->groups->ofTenantForShare($tenantId) as $group) {
            array_push($tuples, TenancyTuples::of($group), ...array_map(TenancyTuples::of(...), $this->groupMembers->ofGroup($tenantId, $group->id())));
        }
        foreach ($this->roles->ofTenantForShare($tenantId) as $role) {
            array_push($tuples, TenancyTuples::tenantOfRole($tenantId, $role->id()), ...array_map(TenancyTuples::of(...), $this->assignments->ofRoleForShare($tenantId, $role->id())));
        }
        $this->tuples->write($tuples);
    }

    public function removeTenantNow(Tenant $tenant): void
    {
        $this->entityManager->flush();
        $tenantId = $tenant->tenantId();
        $objects = [
            TenancyTuples::tenant($tenantId),
            ...array_map(static fn(Group $group): string => TenancyTuples::group($tenantId, $group->id()), $this->groups->ofTenantForShare($tenantId)),
            ...array_map(static fn(Role $role): string => TenancyTuples::role($tenantId, $role->id()), $this->roles->ofTenantForShare($tenantId)),
        ];
        $tuples = array_merge(...array_map($this->tuples->ofObject(...), $objects));
        $this->tuples->write([], array_values(array_filter($tuples, TenancyTuples::isOwned(...))));
    }

    public function syncOrganization(Ulid $organizationId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::organization($organizationId));
        $expected = array_map(TenancyTuples::of(...), $this->organizationAdmins->ofOrganizationForShare($organizationId));

        return $this->writer->repair($expected, $actual);
    }

    public function syncCell(Uuid $cellId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::cell($cellId));
        $cell = $this->cells->findForShare();
        $expected = null !== $cell?->operatorId() && $cell->cellNamespace()->equals($cellId) ? [TenancyTuples::of($cell)] : [];

        return $this->writer->repair($expected, $actual);
    }

    /**
     * The tuples of the tenant that its row, its memberships and the permissions of its roles grant, those rows locked for
     * share until the transaction ends.
     *
     * @return list<TupleKey>
     */
    private function granted(Tenant $tenant): array
    {
        $tenantId = $tenant->tenantId();

        return [
            TenancyTuples::of($tenant),
            ...array_map(TenancyTuples::of(...), $this->memberships->ofTenantForShare($tenantId)),
            ...array_merge(...array_map(static fn(Role $role): array => TenancyTuples::rolePermissions($tenantId, $role->id(), $role->permissions()), $this->roles->ofTenantForShare($tenantId))),
        ];
    }

    /**
     * What the row grants now, read again with its lock for share: nothing once it is gone, or its tenant grants no access.
     *
     * @return list<TupleKey>
     */
    private function standing(Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember $row): array
    {
        if (!$row instanceof OrganizationAdmin && !$row instanceof CellBootstrap && !$this->granting->has($row->tenantId())) {
            return [];
        }
        $current = match (true) {
            $row instanceof OrganizationAdmin => $this->organizationAdmins->ofUserForShare($row->organizationId(), $row->userId()),
            $row instanceof Membership => $this->memberships->ofUserForShare($row->tenantId(), $row->userId()),
            $row instanceof Role => $this->roles->findForShare($row->tenantId(), $row->id()),
            $row instanceof Group => $this->groups->findForShare($row->tenantId(), $row->id()),
            $row instanceof CellBootstrap => $row,
            default => $this->groupMembers->findForShare($row->tenantId(), $row->id()),
        };

        return match (true) {
            null === $current => [],
            $current instanceof Role => TenancyTuples::ofRole($current),
            default => [TenancyTuples::of($current)],
        };
    }
}
