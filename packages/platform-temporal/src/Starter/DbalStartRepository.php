<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Persistence\System\SystemConnection;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The workflow_start table on the system connection, which row-level security lets see the rows of every tenant.
 */
final readonly class DbalStartRepository implements StartRepository
{
    public function __construct(private SystemConnection $connection) {}

    public function due(DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('position', 'id', 'tenant_id', 'workflow_type', 'workflow_id', 'task_queue', 'input', 'traceparent', 'refusals')
            ->from('workflow_start')
            ->where('next_attempt_at <= :now')
            ->orderBy('position')
            ->setMaxResults($limit)
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(fn(array $row): PendingStart => new PendingStart(
            self::integer($row['position'] ?? null),
            self::text($row['id'] ?? null),
            Ulid::fromString(self::text($row['tenant_id'] ?? null))->toBase32(),
            self::text($row['workflow_type'] ?? null),
            self::text($row['workflow_id'] ?? null),
            self::text($row['task_queue'] ?? null),
            $this->input($row['input'] ?? null),
            self::text($row['traceparent'] ?? null),
            self::integer($row['refusals'] ?? null),
        ), $rows);
    }

    public function confirm(PendingStart $start): void
    {
        $this->connection->createQueryBuilder()
            ->delete('workflow_start')
            ->where('position = :position')
            ->setParameter('position', $start->position)
            ->executeStatement();
    }

    public function postpone(PendingStart $start, DateTimeImmutable $nextAttempt, string $reason): void
    {
        $this->connection->createQueryBuilder()
            ->update('workflow_start')
            ->set('refusals', 'refusals + 1')
            ->set('last_refusal', ':reason')
            ->set('next_attempt_at', ':next')
            ->where('position = :position')
            ->setParameter('reason', $reason)
            ->setParameter('next', self::wholeSecond($nextAttempt), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('position', $start->position)
            ->executeStatement();
    }

    public function backlog(): Backlog
    {
        $row = $this->connection->createQueryBuilder()
            ->select('count(*) AS pending', 'min(created_at) AS oldest')
            ->from('workflow_start')
            ->executeQuery()
            ->fetchAssociative();
        $oldest = $this->connection->convertToPHPValue($row['oldest'] ?? null, Types::DATETIMETZ_IMMUTABLE);

        return new Backlog(self::integer($row['pending'] ?? 0), $oldest instanceof DateTimeImmutable ? $oldest : null);
    }

    /**
     * The column keeps whole seconds and would cut the fraction, which shortens the wait.
     */
    private static function wholeSecond(DateTimeImmutable $time): DateTimeImmutable
    {
        return '000000' === $time->format('u') ? $time : $time->modify('+1 second');
    }

    /**
     * @return list<string>
     */
    private function input(mixed $value): array
    {
        $input = $this->connection->convertToPHPValue($value, Types::JSON);

        return is_array($input) ? array_map(self::text(...), array_values($input)) : throw new LogicException('The input of a workflow start is no list.');
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) ? $value : throw new LogicException(sprintf('Expected an integer from a workflow start, got %s.', get_debug_type($value)));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new LogicException(sprintf('Expected text from a workflow start, got %s.', get_debug_type($value)));
    }
}
