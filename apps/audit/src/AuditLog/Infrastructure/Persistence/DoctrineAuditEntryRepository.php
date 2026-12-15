<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineAuditEntryRepository implements AuditEntryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(AuditEntry $entry): void
    {
        $this->entityManager->persist($entry);
    }

    public function newestOlderThan(Ulid $tenantId, AuditEntryFilter $filter, ?AuditEntryPosition $position, int $limit): array
    {
        $query = $this->matching($tenantId, $filter)
            ->orderBy('e.occurredAt', SortDirection::Descending)
            ->addOrderBy('e.id', SortDirection::Descending)
            ->setMaxResults($limit);
        if (null !== $position) {
            // The bound on the time alone lets PostgreSQL leave out the partitions of later months.
            $query->andWhere('e.occurredAt <= :positionAt')
                ->andWhere('e.occurredAt < :positionAt OR e.id < :positionId');
            self::bindPosition($query, $position);
        }

        return $this->entries($query);
    }

    public function oldestNewerThan(Ulid $tenantId, AuditEntryFilter $filter, AuditEntryPosition $position, int $limit): array
    {
        $query = $this->matching($tenantId, $filter)
            ->andWhere('e.occurredAt >= :positionAt')
            ->andWhere('e.occurredAt > :positionAt OR e.id > :positionId')
            ->orderBy('e.occurredAt', SortDirection::Ascending)
            ->addOrderBy('e.id', SortDirection::Ascending)
            ->setMaxResults($limit);
        self::bindPosition($query, $position);

        return $this->entries($query);
    }

    private function matching(Ulid $tenantId, AuditEntryFilter $filter): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(AuditEntry::class, 'e')
            ->where('e.tenantId = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
        if (null !== $filter->actor) {
            $query->andWhere('e.actor = :actor')->setParameter('actor', $filter->actor, Types::STRING);
        }
        if (null !== $filter->action) {
            $query->andWhere('e.action = :action')->setParameter('action', $filter->action->value, Types::STRING);
        }
        if (null !== $filter->resourceType) {
            $query->andWhere('e.resourceType = :resourceType')->setParameter('resourceType', $filter->resourceType, Types::STRING);
        }
        if (null !== $filter->resourceId) {
            $query->andWhere('e.resourceId = :resourceId')->setParameter('resourceId', $filter->resourceId, UuidType::NAME);
        }
        if (null !== $filter->from) {
            $query->andWhere('e.occurredAt >= :from')->setParameter('from', $filter->from, Types::DATETIMETZ_IMMUTABLE);
        }
        if (null !== $filter->to) {
            $query->andWhere('e.occurredAt < :to')->setParameter('to', $filter->to, Types::DATETIMETZ_IMMUTABLE);
        }

        return $query;
    }

    private static function bindPosition(QueryBuilder $query, AuditEntryPosition $position): void
    {
        $query->setParameter('positionAt', $position->occurredAt, Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('positionId', $position->id, UlidType::NAME);
    }

    /**
     * @return list<AuditEntry>
     */
    private function entries(QueryBuilder $query): array
    {
        /** @var list<AuditEntry> */
        return $query->getQuery()->getResult();
    }
}
