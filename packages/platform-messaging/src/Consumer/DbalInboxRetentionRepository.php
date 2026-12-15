<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Persistence\System\SystemConnection;

/**
 * The inbox table on the system connection, which row-level security lets see the rows of every tenant.
 */
final readonly class DbalInboxRetentionRepository implements InboxRetentionRepository
{
    public function __construct(private SystemConnection $connection) {}

    public function prune(DateTimeImmutable $before, int $limit): int
    {
        $expired = $this->connection->createQueryBuilder()
            ->select('tenant_id', 'id')
            ->from('inbox')
            ->where('processed_at < :before')
            ->orderBy('processed_at')
            ->setMaxResults($limit);

        return (int) $this->connection->createQueryBuilder()
            ->delete('inbox')
            ->where(sprintf('(tenant_id, id) IN (%s)', $expired->getSQL()))
            ->setParameter('before', $before, Types::DATETIMETZ_IMMUTABLE)
            ->executeStatement();
    }
}
