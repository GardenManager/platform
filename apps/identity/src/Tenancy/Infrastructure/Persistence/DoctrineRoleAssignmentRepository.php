<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * PostgreSQL locks no row on the optional side of a join, and a lock of a joined membership would break the order of
 * the locks. So a method that locks selects the ids alone, and then reads the assignments with what they name, past the
 * changes that the command has not flushed.
 */
final readonly class DoctrineRoleAssignmentRepository implements RoleAssignmentRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(RoleAssignment $assignment): void
    {
        $this->entityManager->persist($assignment);
    }

    public function findForShare(Ulid $tenantId, Ulid $assignmentId): ?RoleAssignment
    {
        $query = $this->assignments($tenantId)->andWhere('a.id = :assignmentId')->setParameter('assignmentId', $assignmentId, UlidType::NAME);

        return $this->locked($query, LockMode::PESSIMISTIC_READ)[0] ?? null;
    }

    public function toMemberForUpdate(Ulid $tenantId, Ulid $roleId, Uuid $userId): ?RoleAssignment
    {
        return $this->locked($this->ofUser($this->ofRole($this->assignments($tenantId), $roleId), $userId), LockMode::PESSIMISTIC_WRITE)[0] ?? null;
    }

    public function toGroupForUpdate(Ulid $tenantId, Ulid $roleId, Ulid $groupId): ?RoleAssignment
    {
        return $this->locked($this->toGroup($this->ofRole($this->assignments($tenantId), $roleId), $groupId), LockMode::PESSIMISTIC_WRITE)[0] ?? null;
    }

    public function assigneesOf(Ulid $tenantId, Ulid $roleId): RoleAssignees
    {
        /** @var array{users: int|string, groups: int|string} $counts */
        $counts = $this->ofRole($this->assignments($tenantId), $roleId)
            ->select("COUNT(IDENTITY(a.membership, 'id')) AS users", "COUNT(IDENTITY(a.group, 'id')) AS groups")
            ->getQuery()
            ->getSingleResult();

        return new RoleAssignees((int) $counts['users'], (int) $counts['groups']);
    }

    public function ofRoleForUpdate(Ulid $tenantId, Ulid $roleId): array
    {
        return $this->locked($this->ofRole($this->assignments($tenantId), $roleId), LockMode::PESSIMISTIC_WRITE);
    }

    public function ofRoleForShare(Ulid $tenantId, Ulid $roleId): array
    {
        return $this->locked($this->ofRole($this->assignments($tenantId), $roleId), LockMode::PESSIMISTIC_READ);
    }

    public function ofTenant(Ulid $tenantId, int $limit): array
    {
        return self::read($this->joined($tenantId)->orderBy('a.id', SortDirection::Ascending)->setMaxResults($limit));
    }

    public function ofMemberForUpdate(Ulid $tenantId, Uuid $userId): array
    {
        return $this->locked($this->ofUser($this->assignments($tenantId), $userId), LockMode::PESSIMISTIC_WRITE);
    }

    public function ofGroupForUpdate(Ulid $tenantId, Ulid $groupId): array
    {
        return $this->locked($this->toGroup($this->assignments($tenantId), $groupId), LockMode::PESSIMISTIC_WRITE);
    }

    public function ofGroup(Ulid $tenantId, Ulid $groupId): array
    {
        return self::read($this->toGroup($this->joined($tenantId), $groupId)->orderBy('a.id', SortDirection::Ascending));
    }

    public function reaching(Ulid $tenantId, Uuid $userId): array
    {
        $query = $this->joined($tenantId);
        $groups = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(GroupMember::class, 'n')
            ->join('n.membership', 'u')
            ->where('IDENTITY(n.tenant) = IDENTITY(a.tenant)')
            ->andWhere("IDENTITY(n.group, 'id') = IDENTITY(a.group, 'id')")
            ->andWhere('u.userId = :userId');

        return self::read($query
            ->andWhere($query->expr()->orX('m.userId = :userId', $query->expr()->exists($groups->getDQL())))
            ->setParameter('userId', $userId, UuidType::NAME)
            ->orderBy('a.id', SortDirection::Ascending));
    }

    public function ofRoleAfter(Ulid $tenantId, Ulid $roleId, ?Ulid $after, int $limit): array
    {
        $query = $this->ofRole($this->joined($tenantId), $roleId)->orderBy('a.id', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('a.id > :after')->setParameter('after', $after, UlidType::NAME);
        }

        return self::read($query);
    }

    public function ofRoleBefore(Ulid $tenantId, Ulid $roleId, Ulid $before, int $limit): array
    {
        return self::read($this->ofRole($this->joined($tenantId), $roleId)
            ->andWhere('a.id < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('a.id', SortDirection::Descending)
            ->setMaxResults($limit));
    }

    public function remove(RoleAssignment $assignment): void
    {
        $this->entityManager->remove($assignment);
    }

    public function removeAll(Ulid $tenantId, Ulid $roleId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(RoleAssignment::class, 'a')
            ->where('IDENTITY(a.tenant) = :tenantId')
            ->andWhere("IDENTITY(a.role, 'id') = :roleId")
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('roleId', $roleId, UlidType::NAME)
            ->getQuery()
            ->execute();
    }

    /**
     * Locks the rows of the query in the order of their ids and returns them with what they name.
     *
     * @return list<RoleAssignment>
     */
    private function locked(QueryBuilder $query, LockMode $lock): array
    {
        /** @var list<array{id: Ulid}> $rows */
        $rows = $query->select('a.id')->orderBy('a.id', SortDirection::Ascending)->getQuery()->setLockMode($lock)->getScalarResult();
        if ([] === $rows) {
            return [];
        }

        /** @var list<RoleAssignment> */
        return $query
            ->select('a', 'r', 'm', 'g')
            ->join('a.role', 'r')
            ->leftJoin('a.membership', 'm')
            ->leftJoin('a.group', 'g')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    private function assignments(Ulid $tenantId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(RoleAssignment::class, 'a')
            ->where('IDENTITY(a.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
    }

    /**
     * The assignments with their roles and the memberships and groups they name.
     */
    private function joined(Ulid $tenantId): QueryBuilder
    {
        return $this->assignments($tenantId)->select('a', 'r', 'm', 'g')->join('a.role', 'r')->leftJoin('a.membership', 'm')->leftJoin('a.group', 'g');
    }

    private function ofRole(QueryBuilder $query, Ulid $roleId): QueryBuilder
    {
        return $query->andWhere("IDENTITY(a.role, 'id') = :roleId")->setParameter('roleId', $roleId, UlidType::NAME);
    }

    private function toGroup(QueryBuilder $query, Ulid $groupId): QueryBuilder
    {
        return $query->andWhere("IDENTITY(a.group, 'id') = :groupId")->setParameter('groupId', $groupId, UlidType::NAME);
    }

    private function ofUser(QueryBuilder $query, Uuid $userId): QueryBuilder
    {
        $membership = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(Membership::class, 'u')
            ->where('IDENTITY(u.tenant) = IDENTITY(a.tenant)')
            ->andWhere("u.id = IDENTITY(a.membership, 'id')")
            ->andWhere('u.userId = :userId');

        return $query->andWhere($query->expr()->exists($membership->getDQL()))->setParameter('userId', $userId, UuidType::NAME);
    }

    /**
     * @return list<RoleAssignment>
     */
    private static function read(QueryBuilder $query): array
    {
        /** @var list<RoleAssignment> */
        return $query->getQuery()->getResult();
    }
}
