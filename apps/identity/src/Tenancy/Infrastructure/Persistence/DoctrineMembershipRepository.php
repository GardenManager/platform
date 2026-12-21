<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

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
}
