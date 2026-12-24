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
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Tenancy\TenantContext;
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
        private OrganizationAdminRepository $organizationAdmins,
        private CellBootstrapRepository $cells,
        private EntityManagerInterface $entityManager,
        private TenantContext $context,
    ) {}

    public function grantAfterCommit(Tenant|Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember ...$rows): void
    {
        $grants = [];
        foreach ($rows as $row) {
            array_push($grants, ...($row instanceof Role ? TenancyTuples::ofRole($row) : [TenancyTuples::of($row)]));
        }
        $inTenant = null !== $this->context->current();
        $this->writer->writeAfterCommit($grants, fn(): array => array_merge(...array_map(fn(Tenant|Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember $row): array => $this->standing($row, $inTenant), array_values($rows))));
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
        $this->writer->writeAfterCommit([TenancyTuples::of($owner)], fn(): array => $this->standing($owner, true), replaced: TenancyTuples::ofOtherRoles($owner));
    }

    public function demoteNow(Membership $member): void
    {
        $this->entityManager->flush();
        $this->tuples->write([TenancyTuples::of($member)]);
        $this->tuples->write([], TenancyTuples::ofOtherRoles($member));
    }

    public function syncTenant(Ulid $tenantId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::tenant($tenantId));
        $expected = [];
        $tenant = $this->tenants->findForShare($tenantId);
        if (null !== $tenant) {
            $expected[] = TenancyTuples::of($tenant);
        }
        foreach ($this->memberships->ofTenantForShare($tenantId) as $membership) {
            $expected[] = TenancyTuples::of($membership);
        }
        foreach ($this->roles->ofTenantForShare($tenantId) as $role) {
            array_push($expected, ...TenancyTuples::rolePermissions($tenantId, $role->id(), $role->permissions()));
        }

        return $this->writer->repair($expected, $actual);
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
     * What the row grants now, read again with its lock for share: nothing once it is gone. Row-level security hides the
     * rows of a tenant that a command created outside every tenant, so those count as they are, as do the tenant itself
     * and the operator of the cell, which no command revokes.
     *
     * @return list<TupleKey>
     */
    private function standing(Tenant|Membership|OrganizationAdmin|CellBootstrap|Role|Group|GroupMember $row, bool $inTenant): array
    {
        $current = match (true) {
            $row instanceof OrganizationAdmin => $this->organizationAdmins->ofUserForShare($row->organizationId(), $row->userId()),
            !$inTenant => $row,
            $row instanceof Membership => $this->memberships->ofUserForShare($row->tenantId(), $row->userId()),
            $row instanceof Role => $this->roles->findForShare($row->tenantId(), $row->id()),
            $row instanceof Group => $this->groups->findForShare($row->tenantId(), $row->id()),
            $row instanceof GroupMember => $this->groupMembers->findForShare($row->tenantId(), $row->id()),
            default => $row,
        };

        return match (true) {
            null === $current => [],
            $current instanceof Role => TenancyTuples::ofRole($current),
            default => [TenancyTuples::of($current)],
        };
    }
}
