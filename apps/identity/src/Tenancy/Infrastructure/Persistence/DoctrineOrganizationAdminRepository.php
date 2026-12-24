<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineOrganizationAdminRepository implements OrganizationAdminRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(OrganizationAdmin $admin): void
    {
        $this->entityManager->persist($admin);
    }

    public function ofUser(Ulid $organizationId, Uuid $userId): ?OrganizationAdmin
    {
        /** @var OrganizationAdmin|null */
        return $this->admin($organizationId, $userId)->getQuery()->getOneOrNullResult();
    }

    public function ofUserForShare(Ulid $organizationId, Uuid $userId): ?OrganizationAdmin
    {
        /** @var OrganizationAdmin|null */
        return $this->admin($organizationId, $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function ofOrganizationForShare(Ulid $organizationId): array
    {
        /** @var list<OrganizationAdmin> */
        return $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OrganizationAdmin::class, 'a')
            ->where('IDENTITY(a.organization) = :organizationId')
            ->setParameter('organizationId', $organizationId, UlidType::NAME)
            ->orderBy('a.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function ofOrganizationForUpdate(Ulid $organizationId): array
    {
        /** @var list<OrganizationAdmin> */
        return $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OrganizationAdmin::class, 'a')
            ->where('IDENTITY(a.organization) = :organizationId')
            ->setParameter('organizationId', $organizationId, UlidType::NAME)
            ->orderBy('a.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function remove(OrganizationAdmin $admin): void
    {
        $this->entityManager->remove($admin);
    }

    private function admin(Ulid $organizationId, Uuid $userId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OrganizationAdmin::class, 'a')
            ->where('IDENTITY(a.organization) = :organizationId')
            ->andWhere('a.userId = :userId')
            ->setParameter('organizationId', $organizationId, UlidType::NAME)
            ->setParameter('userId', $userId, UuidType::NAME);
    }
}
