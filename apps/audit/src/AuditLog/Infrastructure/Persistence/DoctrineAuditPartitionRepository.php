<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;

final readonly class DoctrineAuditPartitionRepository implements AuditPartitionRepository
{
    private const string PARENT = "'public.audit_entry'::regclass";
    /**
     * How long a change of the partitions waits for its lock on audit_entry, which holds up the reads and inserts that
     * queue behind it.
     */
    private const string LOCK_TIMEOUT = '5s';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function mayChangePartitions(): bool
    {
        return true === $this->connection()->createQueryBuilder()
            ->select("pg_has_role(c.relowner, 'MEMBER')")
            ->from('pg_class', 'c')
            ->where('c.oid = ' . self::PARENT)
            ->fetchOne();
    }

    public function months(): array
    {
        $names = $this->connection()->createQueryBuilder()
            ->select('c.relname')
            ->from('pg_inherits', 'i')
            ->innerJoin('i', 'pg_class', 'c', 'c.oid = i.inhrelid')
            ->where('i.inhparent = ' . self::PARENT)
            ->orderBy('c.relname')
            ->fetchFirstColumn();
        $months = [];
        foreach ($names as $name) {
            $month = is_string($name) ? PartitionMonth::fromPartitionName($name) : null;
            if (null !== $month) {
                $months[] = $month;
            }
        }

        return $months;
    }

    public function lockPartitions(): void
    {
        $connection = $this->connection();
        $connection->executeStatement(sprintf("SET LOCAL lock_timeout = '%s'", self::LOCK_TIMEOUT));
        // The lock audit_entry_create_partition() takes too: it conflicts with itself, not with reads and inserts.
        $connection->executeStatement('LOCK TABLE public.audit_entry IN SHARE UPDATE EXCLUSIVE MODE');
    }

    public function create(PartitionMonth $month): void
    {
        $this->connection()->createQueryBuilder()
            ->select('audit_entry_create_partition(:day)')
            ->setParameter('day', $month->firstDay->format('Y-m-d'))
            ->fetchOne();
    }

    public function drop(PartitionMonth $month): void
    {
        $connection = $this->connection();
        $connection->executeStatement($connection->getDatabasePlatform()->getDropTableSQL('public.' . $month->partitionName()));
    }

    public function record(AuditPartitionChange $change): void
    {
        $this->entityManager->persist($change);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
