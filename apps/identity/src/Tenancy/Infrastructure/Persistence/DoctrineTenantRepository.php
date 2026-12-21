<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineTenantRepository implements TenantRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Tenant $tenant): void
    {
        $this->entityManager->persist($tenant);
    }

    public function find(Ulid $tenantId): ?Tenant
    {
        return $this->entityManager->find(Tenant::class, $tenantId);
    }

    public function findForShare(Ulid $tenantId): ?Tenant
    {
        $tenant = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Tenant::class, 't')
            ->where('t.tenantId = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $tenant instanceof Tenant ? $tenant : null;
    }

    public function ofMemberAfter(Uuid $userId, ?Ulid $after, int $limit): array
    {
        $query = $this->ofMember($userId)->orderBy('t.tenantId', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('t.tenantId > :after')->setParameter('after', $after, UlidType::NAME);
        }

        return $this->tenants($query);
    }

    public function ofMemberBefore(Uuid $userId, Ulid $before, int $limit): array
    {
        $query = $this->ofMember($userId)
            ->andWhere('t.tenantId < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('t.tenantId', SortDirection::Descending)
            ->setMaxResults($limit);

        return $this->tenants($query);
    }

    private function ofMember(Uuid $userId): QueryBuilder
    {
        $membership = $this->entityManager->createQueryBuilder()
            ->select('m.id')
            ->from(Membership::class, 'm')
            ->where('m.tenant = t')
            ->andWhere('m.userId = :userId');

        return $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Tenant::class, 't')
            ->where(sprintf('EXISTS (%s)', $membership->getDQL()))
            ->setParameter('userId', $userId, UuidType::NAME);
    }

    /**
     * @return list<Tenant>
     */
    private function tenants(QueryBuilder $query): array
    {
        /** @var list<Tenant> */
        return $query->getQuery()->getResult();
    }
}
