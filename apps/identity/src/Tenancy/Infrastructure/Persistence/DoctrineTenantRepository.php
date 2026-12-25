<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantAccess;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\AccessibleTenant;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

final readonly class DoctrineTenantRepository implements TenantRepository
{
    private const string THROUGH_MEMBERSHIP = 'throughMembership';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Tenant $tenant): void
    {
        $this->entityManager->persist($tenant);
    }

    public function remove(Tenant $tenant): void
    {
        $this->entityManager->remove($tenant);
    }

    public function find(Ulid $tenantId): ?Tenant
    {
        return $this->entityManager->find(Tenant::class, $tenantId);
    }

    public function findForShare(Ulid $tenantId): ?Tenant
    {
        return $this->locked($tenantId, LockMode::PESSIMISTIC_READ);
    }

    public function findForUpdate(Ulid $tenantId): ?Tenant
    {
        return $this->locked($tenantId, LockMode::PESSIMISTIC_WRITE);
    }

    public function accessibleAfter(Uuid $userId, ?Ulid $after, int $limit): array
    {
        $query = $this->accessible($userId)->orderBy('t.tenantId', SortDirection::Ascending)->setMaxResults($limit);
        if (null !== $after) {
            $query->andWhere('t.tenantId > :after')->setParameter('after', $after, UlidType::NAME);
        }

        return $this->tenants($query);
    }

    public function accessibleBefore(Uuid $userId, Ulid $before, int $limit): array
    {
        $query = $this->accessible($userId)
            ->andWhere('t.tenantId < :before')
            ->setParameter('before', $before, UlidType::NAME)
            ->orderBy('t.tenantId', SortDirection::Descending)
            ->setMaxResults($limit);

        return $this->tenants($query);
    }

    private function locked(Ulid $tenantId, LockMode $mode): ?Tenant
    {
        $tenant = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Tenant::class, 't')
            ->where('t.tenantId = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME)
            ->getQuery()
            ->setLockMode($mode)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $tenant instanceof Tenant ? $tenant : null;
    }

    private function accessible(Uuid $userId): QueryBuilder
    {
        $membership = fn(string $alias): string => $this->entityManager->createQueryBuilder()
            ->select(sprintf('%s.id', $alias))
            ->from(Membership::class, $alias)
            ->where(sprintf('%s.tenant = t', $alias))
            ->andWhere(sprintf('%s.userId = :userId', $alias))
            ->getDQL();
        $admin = $this->entityManager->createQueryBuilder()
            ->select('a.id')
            ->from(OrganizationAdmin::class, 'a')
            ->where('IDENTITY(a.organization) = IDENTITY(t.organization)')
            ->andWhere('a.userId = :userId');

        return $this->entityManager->createQueryBuilder()
            ->select('t')
            ->addSelect(sprintf('CASE WHEN EXISTS (%s) THEN true ELSE false END AS %s', $membership('m'), self::THROUGH_MEMBERSHIP))
            ->from(Tenant::class, 't')
            ->where(sprintf('EXISTS (%s) OR EXISTS (%s)', $membership('n'), $admin->getDQL()))
            ->setParameter('userId', $userId, UuidType::NAME);
    }

    /**
     * @return list<AccessibleTenant>
     */
    private function tenants(QueryBuilder $query): array
    {
        $rows = $query->getQuery()->getResult();
        if (!is_array($rows)) {
            throw new UnexpectedValueException('The query of the accessible tenants answered no rows.');
        }

        return array_values(array_map(static function (mixed $row): AccessibleTenant {
            $tenant = is_array($row) ? $row[0] ?? null : null;
            $throughMembership = is_array($row) ? $row[self::THROUGH_MEMBERSHIP] ?? null : null;
            if (!$tenant instanceof Tenant || !is_bool($throughMembership)) {
                throw new UnexpectedValueException('A row of the accessible tenants is no tenant with how the user reaches it.');
            }

            return new AccessibleTenant($tenant, $throughMembership ? TenantAccess::Member : TenantAccess::OrganizationAdmin);
        }, $rows));
    }
}
