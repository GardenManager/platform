<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\GroupAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Persistence\TenantTransaction;
use Symfony\Component\Uid\Ulid;

/**
 * The tuples of the groups in OpenFGA. The lock of the row of a group keeps its members too, as every command that
 * changes them takes it for update.
 */
final readonly class OpenFgaGroupAccess implements GroupAccess
{
    public function __construct(
        private TupleStore $tuples,
        private AccessTupleWriter $writer,
        private GroupRepository $groups,
        private GroupMemberRepository $members,
        private EntityManagerInterface $entityManager,
        private TenantTransaction $transaction,
        private RecentAuthorizationWrites $recentWrites,
        private GrantingTenants $granting,
    ) {}

    public function removeNow(Principal $actor, Group $group, RoleAssignment ...$assignments): void
    {
        $this->entityManager->flush();
        $this->tuples->write([], [
            ...array_map(TenancyTuples::of(...), array_values($assignments)),
            ...$this->tuples->ofObject(TenancyTuples::group($group->tenantId(), $group->id())),
        ]);
        $this->transaction->afterCommit(fn() => $this->recentWrites->record($actor));
    }

    public function syncGroup(Ulid $tenantId, Ulid $groupId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::group($tenantId, $groupId));
        $group = $this->granting->has($tenantId) ? $this->groups->findForShare($tenantId, $groupId) : null;
        $expected = null === $group ? [] : [
            TenancyTuples::of($group),
            ...array_map(TenancyTuples::of(...), $this->members->ofGroup($tenantId, $groupId)),
        ];

        return $this->writer->repair($expected, $actual);
    }
}
