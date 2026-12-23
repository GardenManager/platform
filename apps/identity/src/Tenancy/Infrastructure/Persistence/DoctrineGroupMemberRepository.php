<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineGroupMemberRepository implements GroupMemberRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(GroupMember $member): void
    {
        $this->entityManager->persist($member);
    }

    public function ofUser(Ulid $tenantId, Ulid $groupId, Uuid $userId): ?GroupMember
    {
        /** @var GroupMember|null */
        return $this->members($tenantId, $groupId)
            ->andWhere('s.userId = :userId')
            ->setParameter('userId', $userId, UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function ofGroup(Ulid $tenantId, Ulid $groupId): array
    {
        /** @var list<GroupMember> */
        return $this->members($tenantId, $groupId)->orderBy('m.id', SortDirection::Ascending)->getQuery()->getResult();
    }

    public function ofGroupAfter(Ulid $tenantId, Ulid $groupId, ?Ulid $after, int $limit): array
    {
        $query = $this->members($tenantId, $groupId)->orderBy('m.id', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('m.id > :after')->setParameter('after', $after, UlidType::NAME);
        }

        /** @var list<GroupMember> */
        return $query->getQuery()->getResult();
    }

    public function ofGroupBefore(Ulid $tenantId, Ulid $groupId, Ulid $before, int $limit): array
    {
        /** @var list<GroupMember> */
        return $this->members($tenantId, $groupId)
            ->andWhere('m.id < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('m.id', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function remove(GroupMember $member): void
    {
        $this->entityManager->remove($member);
    }

    public function removeAll(Ulid $tenantId, Ulid $groupId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(GroupMember::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->andWhere("IDENTITY(m.group, 'id') = :groupId")
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('groupId', $groupId, UlidType::NAME)
            ->getQuery()
            ->execute();
    }

    /**
     * The members of the group with their memberships, which name the users.
     */
    private function members(Ulid $tenantId, Ulid $groupId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('m', 's', 'g')
            ->from(GroupMember::class, 'm')
            ->join('m.membership', 's')
            ->join('m.group', 'g')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->andWhere('g.id = :groupId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('groupId', $groupId, UlidType::NAME);
    }
}
