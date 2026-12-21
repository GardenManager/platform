<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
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

    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): ?Membership
    {
        /** @var Membership|null */
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('IDENTITY(m.tenant) = :tenantId')
            ->andWhere('m.userId = :userId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->setParameter('userId', $userId, UuidType::NAME)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function remove(Membership $membership): void
    {
        $this->entityManager->remove($membership);
    }
}
