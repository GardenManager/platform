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
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineMembershipRepository implements MembershipRepository
{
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
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->andWhere('m.role = :role')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('role', MembershipRole::Owner->value)
            ->orderBy('m.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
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
