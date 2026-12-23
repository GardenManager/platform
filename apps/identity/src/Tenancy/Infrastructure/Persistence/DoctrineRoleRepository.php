<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineRoleRepository implements RoleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Role $role): void
    {
        $this->entityManager->persist($role);
    }

    public function find(Ulid $tenantId, Ulid $roleId): ?Role
    {
        return $this->one($this->role($tenantId, $roleId)->getQuery());
    }

    public function findForUpdate(Ulid $tenantId, Ulid $roleId): ?Role
    {
        return $this->one($this->role($tenantId, $roleId)->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true));
    }

    public function findForShare(Ulid $tenantId, Ulid $roleId): ?Role
    {
        return $this->one($this->role($tenantId, $roleId)->getQuery()->setLockMode(LockMode::PESSIMISTIC_READ)->setHint(Query::HINT_REFRESH, true));
    }

    public function findNamed(Ulid $tenantId, string $name): ?Role
    {
        return $this->one($this->ofTenant($tenantId)->andWhere('r.name = :name')->setParameter('name', $name)->getQuery());
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        /** @var list<Role> */
        return $this->ofTenant($tenantId)
            ->orderBy('r.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $unassignedToMembership = null, ?Ulid $unassignedToGroup = null): array
    {
        $query = $this->listed($tenantId, $unassignedToMembership, $unassignedToGroup)->orderBy('r.id', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('r.id > :after')->setParameter('after', $after, UlidType::NAME);
        }

        /** @var list<Role> */
        return $query->getQuery()->getResult();
    }

    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $unassignedToMembership = null, ?Ulid $unassignedToGroup = null): array
    {
        /** @var list<Role> */
        return $this->listed($tenantId, $unassignedToMembership, $unassignedToGroup)
            ->andWhere('r.id < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('r.id', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function remove(Role $role): void
    {
        $this->entityManager->remove($role);
    }

    /**
     * The roles of the tenant, or those that are assigned to neither the membership nor the group.
     */
    private function listed(Ulid $tenantId, ?Ulid $membershipId, ?Ulid $groupId): QueryBuilder
    {
        $query = $this->ofTenant($tenantId);
        foreach (['membership' => $membershipId, 'group' => $groupId] as $assignee => $id) {
            if (null === $id) {
                continue;
            }
            $assignments = $this->entityManager->createQueryBuilder()
                ->select('1')
                ->from(RoleAssignment::class, 'a_' . $assignee)
                ->where(sprintf('IDENTITY(a_%s.tenant) = IDENTITY(r.tenant)', $assignee))
                ->andWhere(sprintf("IDENTITY(a_%s.role, 'id') = r.id", $assignee))
                ->andWhere(sprintf('IDENTITY(a_%1$s.%1$s, \'id\') = :%1$s', $assignee));
            $query->andWhere($query->expr()->not($query->expr()->exists($assignments->getDQL())))->setParameter($assignee, $id, UlidType::NAME);
        }

        return $query;
    }

    private function role(Ulid $tenantId, Ulid $roleId): QueryBuilder
    {
        return $this->ofTenant($tenantId)->andWhere('r.id = :roleId')->setParameter('roleId', $roleId, UlidType::NAME);
    }

    private function ofTenant(Ulid $tenantId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(Role::class, 'r')
            ->where('IDENTITY(r.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
    }

    /**
     * @param Query<mixed, mixed> $query
     */
    private function one(Query $query): ?Role
    {
        $role = $query->getOneOrNullResult();

        return $role instanceof Role ? $role : null;
    }
}
