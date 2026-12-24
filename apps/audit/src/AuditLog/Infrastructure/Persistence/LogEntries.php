<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Audit\AuditLog\Domain\Entity\LogEntry;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;

/**
 * The rows of the two audit logs: those of a tenant, whose id a caller names, and for null those of the cell, whose table
 * has no tenant.
 */
final readonly class LogEntries
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Appends the entry; false when its log holds the entry of its source event already.
     */
    public function append(?Ulid $tenantId, LogEntry $entry): bool
    {
        $query = $this->entityManager->getConnection()->createQueryBuilder()
            ->insert($this->tableOf($entry))
            ->values([
                'id' => ':id',
                'occurred_at' => ':occurredAt',
                'source_event_id' => ':sourceEventId',
                'actor' => ':actor',
                'on_behalf_of' => ':onBehalfOf',
                'action' => ':action',
                'resource_type' => ':resourceType',
                'resource_id' => ':resourceId',
                'before_values' => ':beforeValues',
                'after_values' => ':afterValues',
                'trace_id' => ':traceId',
            ])
            ->setParameter('id', $entry->id(), UlidType::NAME)
            ->setParameter('occurredAt', $entry->occurredAt(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('sourceEventId', $entry->sourceEventId(), UlidType::NAME)
            ->setParameter('actor', $entry->actor())
            ->setParameter('onBehalfOf', $entry->onBehalfOf())
            ->setParameter('action', $entry->action()->value)
            ->setParameter('resourceType', $entry->resourceType())
            ->setParameter('resourceId', $entry->resourceId(), UuidType::NAME)
            ->setParameter('beforeValues', $entry->beforeValues(), Types::JSONB)
            ->setParameter('afterValues', $entry->afterValues(), Types::JSONB)
            ->setParameter('traceId', $entry->traceId());
        if (null !== $tenantId) {
            $query->setValue('tenant_id', ':tenantId')->setParameter('tenantId', $tenantId, UlidType::NAME);
        }

        try {
            // A savepoint keeps the tenant transaction usable after the unique violation.
            $this->entityManager->getConnection()->transactional(static fn(): int|string => $query->executeStatement());
        } catch (UniqueConstraintViolationException $violation) {
            // PostgreSQL names the index of the partition, never the unique index of the log.
            if ($this->holdsEntryOf($tenantId, $entry)) {
                return false;
            }

            throw $violation;
        }

        return true;
    }

    /**
     * @template T of LogEntry
     *
     * @param class-string<T> $log
     *
     * @return list<T>
     */
    public function newestOlderThan(string $log, ?Ulid $tenantId, AuditEntryFilter $filter, ?AuditEntryPosition $position, int $limit): array
    {
        $query = $this->matching($log, $tenantId, $filter)
            ->orderBy('e.occurredAt', SortDirection::Descending)
            ->addOrderBy('e.id', SortDirection::Descending)
            ->setMaxResults($limit);
        if (null !== $position) {
            // The bound on the time alone lets PostgreSQL leave out the partitions of later months.
            $query->andWhere('e.occurredAt <= :positionAt')
                ->andWhere('e.occurredAt < :positionAt OR e.id < :positionId');
            self::bindPosition($query, $position);
        }

        /** @var list<T> */
        return $query->getQuery()->getResult();
    }

    /**
     * @template T of LogEntry
     *
     * @param class-string<T> $log
     *
     * @return list<T>
     */
    public function oldestNewerThan(string $log, ?Ulid $tenantId, AuditEntryFilter $filter, AuditEntryPosition $position, int $limit): array
    {
        $query = $this->matching($log, $tenantId, $filter)
            ->andWhere('e.occurredAt >= :positionAt')
            ->andWhere('e.occurredAt > :positionAt OR e.id > :positionId')
            ->orderBy('e.occurredAt', SortDirection::Ascending)
            ->addOrderBy('e.id', SortDirection::Ascending)
            ->setMaxResults($limit);
        self::bindPosition($query, $position);

        /** @var list<T> */
        return $query->getQuery()->getResult();
    }

    private function holdsEntryOf(?Ulid $tenantId, LogEntry $entry): bool
    {
        $query = $this->entityManager->getConnection()->createQueryBuilder();
        $query->select('1')
            ->from($this->tableOf($entry))
            ->where($query->expr()->eq('source_event_id', ':sourceEventId'))
            ->andWhere($query->expr()->eq('occurred_at', ':occurredAt'))
            ->setParameter('sourceEventId', $entry->sourceEventId(), UlidType::NAME)
            ->setParameter('occurredAt', $entry->occurredAt(), Types::DATETIMETZ_IMMUTABLE)
            ->setMaxResults(1);
        if (null !== $tenantId) {
            $query->andWhere($query->expr()->eq('tenant_id', ':tenantId'))->setParameter('tenantId', $tenantId, UlidType::NAME);
        }

        return false !== $query->executeQuery()->fetchOne();
    }

    /**
     * @param class-string<LogEntry> $log
     */
    private function matching(string $log, ?Ulid $tenantId, AuditEntryFilter $filter): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($log, 'e');
        if (null !== $tenantId) {
            $query->andWhere('e.tenantId = :tenantId')->setParameter('tenantId', $tenantId, UlidType::NAME);
        }
        if (null !== $filter->actor) {
            $query->andWhere('e.actor = :actor')->setParameter('actor', $filter->actor, Types::STRING);
        }
        if (null !== $filter->action) {
            $query->andWhere('e.action = :action')->setParameter('action', $filter->action->value, Types::STRING);
        }
        if (null !== $filter->kind) {
            $query->andWhere('e.action IN (:actions)')
                ->setParameter('actions', array_map(static fn(AuditAction $action): string => $action->value, $filter->kind->actions()), ArrayParameterType::STRING);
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

    private function tableOf(LogEntry $entry): string
    {
        return $this->entityManager->getClassMetadata($entry::class)->getTableName();
    }
}
