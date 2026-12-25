<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineGroupRepository implements GroupRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Group $group): void
    {
        $this->entityManager->persist($group);
    }

    public function find(Ulid $tenantId, Ulid $groupId): ?Group
    {
        return $this->one($this->group($tenantId, $groupId)->getQuery());
    }

    public function findForUpdate(Ulid $tenantId, Ulid $groupId): ?Group
    {
        return $this->one($this->group($tenantId, $groupId)->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true));
    }

    public function findForShare(Ulid $tenantId, Ulid $groupId): ?Group
    {
        return $this->one($this->group($tenantId, $groupId)->getQuery()->setLockMode(LockMode::PESSIMISTIC_READ)->setHint(Query::HINT_REFRESH, true));
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        /** @var list<Group> */
        return $this->ofTenant($tenantId)
            ->orderBy('g.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function findNamed(Ulid $tenantId, string $name): ?Group
    {
        return $this->one($this->ofTenant($tenantId)->andWhere('g.name = :name')->setParameter('name', $name)->getQuery());
    }

    public function ofUser(Ulid $tenantId, Uuid $userId): array
    {
        /** @var list<Group> */
        return $this->withMember($tenantId, $userId)->getQuery()->getResult();
    }

    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): array
    {
        /** @var list<Group> */
        return $this->withMember($tenantId, $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $withoutRole = null): array
    {
        $query = $this->listed($tenantId, $withoutRole)->orderBy('g.id', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('g.id > :after')->setParameter('after', $after, UlidType::NAME);
        }

        /** @var list<Group> */
        return $query->getQuery()->getResult();
    }

    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $withoutRole = null): array
    {
        /** @var list<Group> */
        return $this->listed($tenantId, $withoutRole)
            ->andWhere('g.id < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('g.id', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function remove(Group $group): void
    {
        $this->entityManager->remove($group);
    }

    /**
     * The groups of the tenant, or those that the role is not assigned to.
     */
    private function listed(Ulid $tenantId, ?Ulid $withoutRole): QueryBuilder
    {
        $query = $this->ofTenant($tenantId);
        if (null === $withoutRole) {
            return $query;
        }
        $assignments = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(RoleAssignment::class, 'a')
            ->where('IDENTITY(a.tenant) = IDENTITY(g.tenant)')
            ->andWhere("IDENTITY(a.group, 'id') = g.id")
            ->andWhere("IDENTITY(a.role, 'id') = :roleId");

        return $query->andWhere($query->expr()->not($query->expr()->exists($assignments->getDQL())))->setParameter('roleId', $withoutRole, UlidType::NAME);
    }

    private function group(Ulid $tenantId, Ulid $groupId): QueryBuilder
    {
        return $this->ofTenant($tenantId)->andWhere('g.id = :groupId')->setParameter('groupId', $groupId, UlidType::NAME);
    }

    private function withMember(Ulid $tenantId, Uuid $userId): QueryBuilder
    {
        $query = $this->ofTenant($tenantId);
        $groups = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(GroupMember::class, 'm')
            ->join('m.membership', 's')
            ->where('IDENTITY(m.tenant) = IDENTITY(g.tenant)')
            ->andWhere("IDENTITY(m.group, 'id') = g.id")
            ->andWhere('s.userId = :userId');

        return $query
            ->andWhere($query->expr()->exists($groups->getDQL()))
            ->setParameter('userId', $userId, UuidType::NAME)
            ->orderBy('g.id');
    }

    private function ofTenant(Ulid $tenantId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('g')
            ->from(Group::class, 'g')
            ->where('IDENTITY(g.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
    }

    /**
     * @param Query<mixed, mixed> $query
     */
    private function one(Query $query): ?Group
    {
        $group = $query->getOneOrNullResult();

        return $group instanceof Group ? $group : null;
    }
}
