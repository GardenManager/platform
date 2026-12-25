<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use DateInterval;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Deletes the records of activities past the retention, of every tenant.
 */
final readonly class ExpiredExecutions
{
    public const int BATCH = 1000;

    public function __construct(
        private SystemConnection $connection,
        private ClockInterface $clock,
        private int $retentionDays,
    ) {}

    /**
     * @return int how many records it deleted
     */
    public function purge(): int
    {
        $before = $this->clock->now()->sub(new DateInterval(sprintf('P%dD', $this->retentionDays)));
        $expired = $this->connection->createQueryBuilder()
            ->select('tenant_id', 'id')
            ->from(ExecutionRecords::TABLE)
            ->where('recorded_at <= :before')
            ->orderBy('recorded_at')
            ->setMaxResults(self::BATCH)
            ->getSQL();
        $purged = 0;
        do {
            $deleted = (int) $this->connection->createQueryBuilder()
                ->delete(ExecutionRecords::TABLE)
                ->where(sprintf('(tenant_id, id) IN (%s)', $expired))
                ->setParameter('before', $before, Types::DATETIMETZ_IMMUTABLE)
                ->executeStatement();
            $purged += $deleted;
        } while (self::BATCH === $deleted);

        return $purged;
    }
}
