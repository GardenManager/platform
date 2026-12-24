<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;

final readonly class DoctrineAuditPartitionRepository implements AuditPartitionRepository
{
    /**
     * How long a change of the partitions waits for its lock on an audit log, which holds up the reads and inserts that
     * queue behind it.
     */
    private const string LOCK_TIMEOUT = '5s';
    /**
     * The transaction-level advisory lock that makes the runs of the job change the partitions one after the other.
     */
    private const string LOCK = 'audit_entry partitions';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function mayChangePartitions(): bool
    {
        return array_all(PartitionedLog::cases(), fn(PartitionedLog $log): bool => true === $this->connection()->createQueryBuilder()
            ->select("pg_has_role(c.relowner, 'MEMBER')")
            ->from('pg_class', 'c')
            ->where('c.oid = ' . self::parent($log))
            ->fetchOne());
    }

    public function months(PartitionedLog $log): array
    {
        $names = $this->connection()->createQueryBuilder()
            ->select('c.relname')
            ->from('pg_inherits', 'i')
            ->innerJoin('i', 'pg_class', 'c', 'c.oid = i.inhrelid')
            ->where('i.inhparent = ' . self::parent($log))
            ->orderBy('c.relname')
            ->fetchFirstColumn();
        $months = [];
        foreach ($names as $name) {
            $month = is_string($name) ? PartitionMonth::fromPartitionName($log, $name) : null;
            if (null !== $month) {
                $months[] = $month;
            }
        }

        return $months;
    }

    public function lockPartitions(): void
    {
        $connection = $this->connection();
        $connection->createQueryBuilder()
            ->select("set_config('lock_timeout', :timeout, true)")
            ->setParameter('timeout', self::LOCK_TIMEOUT)
            ->fetchOne();
        $connection->createQueryBuilder()
            ->select('pg_advisory_xact_lock(hashtext(:lock))')
            ->setParameter('lock', self::LOCK)
            ->fetchOne();
    }

    public function create(PartitionedLog $log, PartitionMonth $month): void
    {
        $this->connection()->createQueryBuilder()
            ->select($log->value . '_create_partition(:day)')
            ->setParameter('day', $month->firstDay->format('Y-m-d'))
            ->fetchOne();
    }

    public function drop(PartitionedLog $log, PartitionMonth $month): void
    {
        $connection = $this->connection();
        $connection->executeStatement($connection->getDatabasePlatform()->getDropTableSQL('public.' . $month->partitionName($log)));
    }

    public function record(AuditPartitionChange $change): void
    {
        $this->entityManager->persist($change);
    }

    private static function parent(PartitionedLog $log): string
    {
        return sprintf("'public.%s'::regclass", $log->value);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
