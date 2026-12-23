<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

/**
 * Deletes the idempotency keys past the retention, with the answers they recorded, on a connection that sees the keys
 * of every tenant and of none.
 */
final readonly class ExpiredKeys
{
    public const int BATCH = 1000;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private int $retentionSeconds,
    ) {}

    /**
     * @return int how many keys it deleted
     */
    public function purge(): int
    {
        $before = $this->clock->now()->sub(new DateInterval(sprintf('PT%dS', $this->retentionSeconds)));
        $purged = 0;
        do {
            $deleted = (int) $this->connection->createQueryBuilder()
                ->delete(IdempotencyStore::TABLE)
                ->where(sprintf('id IN (%s)', $this->connection->createQueryBuilder()
                    ->select('id')
                    ->from(IdempotencyStore::TABLE)
                    ->where('created_at <= :before')
                    ->orderBy('created_at')
                    ->setMaxResults(self::BATCH)
                    ->getSQL()))
                ->setParameter('before', $before, Types::DATETIMETZ_IMMUTABLE)
                ->executeStatement();
            $purged += $deleted;
        } while (self::BATCH === $deleted);

        return $purged;
    }
}
