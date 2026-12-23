<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Query\QueryBuilder as SqlQueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineMembershipRepository implements MembershipRepository
{
    /** Maps the case of every script, also in a database whose own LC_CTYPE is C, as CloudNativePG creates one. */
    private const string CASE_MAPPING = 'pg_c_utf8';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Membership $membership): void
    {
        $this->entityManager->persist($membership);
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        /** @var list<Membership> */
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->orderBy('m.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function ownersOfTenantForUpdate(Ulid $tenantId): array
    {
        /** @var list<Membership> */
        return $this->owners($tenantId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function ownersOfTenant(Ulid $tenantId): array
    {
        /** @var list<Membership> */
        return $this->owners($tenantId)->getQuery()->getResult();
    }

    public function ofUser(Ulid $tenantId, Uuid $userId): ?Membership
    {
        /** @var Membership|null */
        return $this->membership($tenantId, $userId)->getQuery()->getOneOrNullResult();
    }

    public function ofUserForShare(Ulid $tenantId, Uuid $userId): ?Membership
    {
        /** @var Membership|null */
        return $this->membership($tenantId, $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): ?Membership
    {
        /** @var Membership|null */
        return $this->membership($tenantId, $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): array
    {
        $query = $this->listed($tenantId, $notInGroup, $withoutRole)->orderBy('m.id', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('m.id > :after')->setParameter('after', $after, UlidType::NAME);
        }

        /** @var list<Membership> */
        return $query->getQuery()->getResult();
    }

    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): array
    {
        /** @var list<Membership> */
        return $this->listed($tenantId, $notInGroup, $withoutRole)
            ->andWhere('m.id < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('m.id', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function matchingAfter(Ulid $tenantId, string $search, ?Ulid $after, int $limit): array
    {
        $query = $this->matching($tenantId, $search)->orderBy('m.id', 'ASC')->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('m.id > :after')->setParameter('after', $after, UlidType::NAME);
        }

        return $this->withIds($tenantId, $query->fetchFirstColumn(), SortDirection::Ascending);
    }

    public function matchingBefore(Ulid $tenantId, string $search, Ulid $before, int $limit): array
    {
        $query = $this->matching($tenantId, $search)
            ->andWhere('m.id < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit);

        return $this->withIds($tenantId, $query->fetchFirstColumn(), SortDirection::Descending);
    }

    public function hasAddress(Ulid $tenantId, string $address): bool
    {
        $query = $this->withRecords($tenantId);

        return false !== $query
            ->andWhere($query->expr()->eq(sprintf('LOWER(u.email COLLATE %s)', self::CASE_MAPPING), ':address'))
            ->setParameter('address', $address)
            ->setMaxResults(1)
            ->fetchOne();
    }

    public function tenantIdsOf(Uuid $userId): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(m.tenant)')
            ->from(Membership::class, 'm')
            ->where('m.userId = :userId')
            ->setParameter('userId', $userId, UuidType::NAME)
            ->orderBy('m.tenant')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(Ulid::fromString(...), $ids);
    }

    public function remove(Membership $membership): void
    {
        $this->entityManager->remove($membership);
    }

    /**
     * The memberships of the tenant, or those of users who are not in the group and that the role is not assigned to.
     */
    private function listed(Ulid $tenantId, ?Ulid $notInGroup, ?Ulid $withoutRole): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
        if (null !== $notInGroup) {
            $members = $this->entityManager->createQueryBuilder()
                ->select('1')
                ->from(GroupMember::class, 'n')
                ->where('IDENTITY(n.tenant) = IDENTITY(m.tenant)')
                ->andWhere("IDENTITY(n.membership, 'id') = m.id")
                ->andWhere("IDENTITY(n.group, 'id') = :groupId");
            $query->andWhere($query->expr()->not($query->expr()->exists($members->getDQL())))->setParameter('groupId', $notInGroup, UlidType::NAME);
        }
        if (null !== $withoutRole) {
            $assignments = $this->entityManager->createQueryBuilder()
                ->select('1')
                ->from(RoleAssignment::class, 'a')
                ->where('IDENTITY(a.tenant) = IDENTITY(m.tenant)')
                ->andWhere("IDENTITY(a.membership, 'id') = m.id")
                ->andWhere("IDENTITY(a.role, 'id') = :roleId");
            $query->andWhere($query->expr()->not($query->expr()->exists($assignments->getDQL())))->setParameter('roleId', $withoutRole, UlidType::NAME);
        }

        return $query;
    }

    /**
     * The ids of the memberships with their user records. The record is an entity of the User module, so the query names
     * its table, as the foreign key of the membership does.
     */
    private function withRecords(Ulid $tenantId): SqlQueryBuilder
    {
        return $this->entityManager->getConnection()->createQueryBuilder()
            ->select('m.id')
            ->from('membership', 'm')
            ->innerJoin('m', 'app_user', 'u', 'u.principal_id = m.user_id')
            ->where('m.tenant_id = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
    }

    /**
     * The ids of the memberships whose user record has the text in its name or its email.
     */
    private function matching(Ulid $tenantId, string $search): SqlQueryBuilder
    {
        $query = $this->withRecords($tenantId);
        $like = static fn(string $column): string => $query->expr()->like(sprintf('LOWER(%s COLLATE %s)', $column, self::CASE_MAPPING), sprintf('LOWER(:search COLLATE %s)', self::CASE_MAPPING), "'!'");

        return $query
            ->andWhere($query->expr()->or($like('u.display_name'), $like('u.email')))
            ->setParameter('search', '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%');
    }

    /**
     * @param array<mixed> $ids
     *
     * @return list<Membership>
     */
    private function withIds(Ulid $tenantId, array $ids, SortDirection $order): array
    {
        /** @var list<Membership> */
        return [] === $ids ? [] : $this->listed($tenantId, null, null)
            ->andWhere('m.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->orderBy('m.id', $order)
            ->getQuery()
            ->getResult();
    }

    private function owners(Ulid $tenantId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->andWhere('m.role = :role')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('role', MembershipRole::Owner->value)
            ->orderBy('m.id');
    }

    private function membership(Ulid $tenantId, Uuid $userId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->andWhere('m.userId = :userId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('userId', $userId, UuidType::NAME);
    }
}
