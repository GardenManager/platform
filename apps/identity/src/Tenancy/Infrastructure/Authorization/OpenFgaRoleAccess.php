<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Persistence\TenantTransaction;
use Symfony\Component\Uid\Ulid;

/**
 * The tuples of the roles in OpenFGA, under the locks of OpenFgaTenancyAccess. The tuples of a permission name the
 * assignees of the role and no user, and those of a group its members, so the principal of the command, who may be one,
 * is recorded as having changed its access itself: once the transaction commits, since the request still answers by the
 * permission it was checked for.
 */
final readonly class OpenFgaRoleAccess implements RoleAccess
{
    public function __construct(
        private TupleStore $tuples,
        private AccessTupleWriter $writer,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private EntityManagerInterface $entityManager,
        private TenantTransaction $transaction,
        private RecentAuthorizationWrites $recentWrites,
        private GrantingTenants $granting,
    ) {}

    public function grantAfterCommit(Principal $actor, Role $role, array $permissions): void
    {
        $this->writer->writeAfterCommit(
            TenancyTuples::rolePermissions($role->tenantId(), $role->id(), $permissions),
            function () use ($role): array {
                $current = $this->granting->has($role->tenantId()) ? $this->roles->findForShare($role->tenantId(), $role->id()) : null;

                return null === $current ? [] : TenancyTuples::ofRole($current);
            },
            fn() => $this->recentWrites->record($actor),
        );
    }

    public function revokeNow(Principal $actor, Role $role, array $permissions): void
    {
        if ([] === $permissions) {
            return;
        }
        $this->entityManager->flush();
        $this->tuples->write([], TenancyTuples::rolePermissions($role->tenantId(), $role->id(), $permissions));
        $this->transaction->afterCommit(fn() => $this->recentWrites->record($actor));
    }

    public function removeNow(Principal $actor, Role $role): void
    {
        $this->entityManager->flush();
        $this->tuples->write([], [
            ...$this->tuples->ofObject(TenancyTuples::tenant($role->tenantId()), user: TenancyTuples::roleAssignees($role->tenantId(), $role->id())),
            ...$this->tuples->ofObject(TenancyTuples::role($role->tenantId(), $role->id())),
        ]);
        $this->transaction->afterCommit(fn() => $this->recentWrites->record($actor));
    }

    public function assignAfterCommit(Principal $actor, RoleAssignment $assignment): void
    {
        $this->writer->writeAfterCommit(
            [TenancyTuples::of($assignment)],
            function () use ($assignment): array {
                $current = $this->granting->has($assignment->tenantId()) ? $this->assignments->findForShare($assignment->tenantId(), $assignment->id()) : null;

                return null === $current ? [] : [TenancyTuples::of($current)];
            },
            fn() => $this->recentWrites->record($actor),
        );
    }

    public function unassignNow(Principal $actor, RoleAssignment ...$assignments): void
    {
        if ([] === $assignments) {
            return;
        }
        $this->entityManager->flush();
        $this->tuples->write([], array_map(TenancyTuples::of(...), array_values($assignments)));
        $this->transaction->afterCommit(fn() => $this->recentWrites->record($actor));
    }

    public function syncRole(Ulid $tenantId, Ulid $roleId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::role($tenantId, $roleId));
        $expected = !$this->granting->has($tenantId) || null === $this->roles->findForShare($tenantId, $roleId) ? [] : [
            TenancyTuples::tenantOfRole($tenantId, $roleId),
            ...array_map(TenancyTuples::of(...), $this->assignments->ofRoleForShare($tenantId, $roleId)),
        ];

        return $this->writer->repair($expected, $actual);
    }
}
