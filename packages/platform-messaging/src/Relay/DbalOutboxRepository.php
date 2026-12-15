<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Persistence\System\SystemConnection;
use LogicException;

/**
 * The outbox table on the system connection, which row-level security lets see the rows of every tenant and of none.
 */
final readonly class DbalOutboxRepository implements OutboxRepository
{
    public function __construct(private SystemConnection $connection) {}

    public function pending(int $limit): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('position', 'id', 'topic', 'aggregateid', 'payload', 'traceparent', 'created_at')
            ->from('outbox')
            ->where('published_at IS NULL')
            ->orderBy('position')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        $events = [];
        foreach ($rows as $row) {
            $events[] = new PendingEvent(
                self::integer($row['position'] ?? null),
                self::text($row['id'] ?? null),
                self::text($row['topic'] ?? null),
                self::text($row['aggregateid'] ?? null),
                self::text($row['payload'] ?? null),
                self::text($row['traceparent'] ?? null),
                $this->time($row['created_at'] ?? null) ?? throw new LogicException('An outbox row has no creation time.'),
            );
        }

        return $events;
    }

    public function markPublished(array $positions): void
    {
        $this->connection->createQueryBuilder()
            ->update('outbox')
            ->set('published_at', 'CURRENT_TIMESTAMP')
            ->where('position IN (:positions)')
            ->andWhere('published_at IS NULL')
            ->setParameter('positions', $positions, ArrayParameterType::INTEGER)
            ->executeStatement();
    }

    public function deletePublished(): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->delete('outbox')
            ->where('published_at IS NOT NULL')
            ->executeStatement();
    }

    public function backlog(): Backlog
    {
        $row = $this->connection->createQueryBuilder()
            ->select('count(*) AS unpublished', 'min(created_at) AS oldest')
            ->from('outbox')
            ->where('published_at IS NULL')
            ->executeQuery()
            ->fetchAssociative();

        return new Backlog(self::integer($row['unpublished'] ?? 0), $this->time($row['oldest'] ?? null));
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }

        throw new LogicException(sprintf('Expected an integer from the outbox, got %s.', get_debug_type($value)));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new LogicException(sprintf('Expected text from the outbox, got %s.', get_debug_type($value)));
    }

    private function time(mixed $value): ?DateTimeImmutable
    {
        $time = $this->connection->convertToPHPValue($value, Types::DATETIMETZ_IMMUTABLE);

        return $time instanceof DateTimeImmutable ? $time : null;
    }
}
