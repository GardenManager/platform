<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

/**
 * Reads the audit logs and the inbox of the test database in every tenant, as the system role, and creates the partition
 * of a month that a test needs as the owner.
 *
 * @phpstan-type Entry array{id: string, tenant_id: string|null, source_event_id: string, occurred_at: string, actor: string, on_behalf_of: string|null, action: string, resource_type: string, resource_id: string|null, before_values: array<mixed>|null, after_values: array<mixed>|null, trace_id: string}
 */
final class AuditLogTables
{
    /**
     * The entries of an audit event in every tenant, or in the log of the cell, whose entries have no tenant.
     *
     * @return list<Entry>
     */
    public static function entriesOf(Ulid $eventId, PartitionedLog $log = PartitionedLog::Tenants): array
    {
        $rows = self::system(static fn(Connection $system): array => $system->fetchAllAssociative(
            "SELECT *, to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS occurred_at FROM {$log->value} WHERE source_event_id = ?",
            [$eventId->toRfc4122()],
        ));

        return array_map(self::entry(...), $rows);
    }

    /**
     * The one entry of an audit event.
     *
     * @return Entry
     */
    public static function entryOf(Ulid $eventId, PartitionedLog $log = PartitionedLog::Tenants): array
    {
        $entries = self::entriesOf($eventId, $log);

        return 1 === count($entries) ? $entries[0] : throw new RuntimeException(sprintf('The event %s has %d entries, expected one.', $eventId, count($entries)));
    }

    /**
     * The tenants of the inbox rows of an event, null for none.
     *
     * @return list<string|null>
     */
    public static function inboxOf(Ulid $eventId): array
    {
        $tenants = self::system(static fn(Connection $system): array => $system->fetchFirstColumn('SELECT tenant_id FROM inbox WHERE id = ?', [$eventId->toRfc4122()]));

        return array_map(static fn(mixed $tenant): ?string => is_string($tenant) || null === $tenant ? $tenant : throw new RuntimeException('Expected a tenant id.'), $tenants);
    }

    /**
     * Deletes the inbox row of an event, as the retention of the consumer does.
     */
    public static function forget(Ulid $eventId): void
    {
        self::system(static fn(Connection $system): int|string => $system->delete('inbox', ['id' => $eventId->toRfc4122()]));
    }

    /**
     * Creates the partition of the month of $day of the log unless it exists.
     *
     * @return string|null the partition it created
     */
    public static function createPartition(DateTimeImmutable $day, PartitionedLog $log = PartitionedLog::Tenants): ?string
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        try {
            $day = $day->setTimezone(new DateTimeZone('UTC'));
            $name = $log->value . '_' . $day->format('Y_m');
            if (false !== $owner->fetchOne('SELECT 1 FROM pg_class WHERE oid = to_regclass(?)', [$name])) {
                return null;
            }
            $owner->fetchOne('SELECT ' . $log->value . '_create_partition(?)', [$day->format('Y-m-d')]);

            return $name;
        } finally {
            $owner->close();
        }
    }

    /**
     * The names of the partitions of the log, in their order.
     *
     * @return list<string>
     */
    public static function partitions(PartitionedLog $log = PartitionedLog::Tenants): array
    {
        $names = self::system(static fn(Connection $system): array => $system->fetchFirstColumn('SELECT inhrelid::regclass::text FROM pg_inherits WHERE inhparent = ?::regclass ORDER BY 1', [$log->value]));

        return array_map(static fn(mixed $name): string => is_string($name) ? $name : throw new RuntimeException('Expected a partition.'), $names);
    }

    /**
     * Leaves exactly the partitions of the log named, creating those that are missing.
     */
    public static function onlyPartitions(PartitionedLog $log, string ...$names): void
    {
        foreach (array_diff(self::partitions($log), $names) as $name) {
            self::dropPartition($name);
        }
        foreach (array_diff($names, self::partitions($log)) as $name) {
            $month = PartitionMonth::fromPartitionName($log, $name) ?? throw new RuntimeException('Expected a partition: ' . $name);
            self::createPartition($month->firstDay, $log);
        }
    }

    public static function dropPartition(string $name): void
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        try {
            $owner->executeStatement('DROP TABLE ' . $owner->quoteSingleIdentifier($name));
        } finally {
            $owner->close();
        }
    }

    /**
     * The payloads of the outbox rows of a type, of a tenant or for null of the cell, oldest first.
     *
     * @return list<string>
     */
    public static function outboxOf(?Ulid $tenantId, string $type): array
    {
        $payloads = self::system(static fn(Connection $system): array => $system->fetchFirstColumn('SELECT payload FROM outbox WHERE tenant_id IS NOT DISTINCT FROM ?::uuid AND type = ? ORDER BY position', [$tenantId?->toRfc4122(), $type]));

        return array_map(static fn(mixed $payload): string => is_string($payload) ? $payload : throw new RuntimeException('Expected a payload.'), $payloads);
    }

    /**
     * Runs $work while PostgreSQL refuses every outbox row of the application.
     */
    public static function withoutOutboxRows(callable $work): void
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        $owner->executeStatement('REVOKE INSERT ON outbox FROM audit_app');
        try {
            $work();
        } finally {
            $owner->executeStatement('GRANT INSERT ON outbox TO audit_app');
            $owner->close();
        }
    }

    /**
     * An entry as its row holds it, its time in UTC and its values decoded.
     *
     * @param array<string, mixed> $row
     *
     * @return Entry
     */
    private static function entry(array $row): array
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null) ? $row[$column] : throw new RuntimeException('Expected a text in ' . $column);
        $optional = static fn(string $column): ?string => null === ($row[$column] ?? null) ? null : $text($column);
        $values = static function (string $column) use ($optional): ?array {
            $json = $optional($column);
            $values = null === $json ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);

            return null === $values || is_array($values) ? $values : throw new RuntimeException('Expected an object in ' . $column);
        };

        return [
            'id' => $text('id'),
            'tenant_id' => $optional('tenant_id'),
            'source_event_id' => $text('source_event_id'),
            'occurred_at' => $text('occurred_at'),
            'actor' => $text('actor'),
            'on_behalf_of' => $optional('on_behalf_of'),
            'action' => $text('action'),
            'resource_type' => $text('resource_type'),
            'resource_id' => $optional('resource_id'),
            'before_values' => $values('before_values'),
            'after_values' => $values('after_values'),
            'trace_id' => $text('trace_id'),
        ];
    }

    /**
     * @template T
     *
     * @param callable(Connection): T $work
     *
     * @return T
     */
    private static function system(callable $work): mixed
    {
        $system = self::connect('DATABASE_SYSTEM_URL');
        try {
            return $work($system);
        } finally {
            $system->close();
        }
    }

    private static function connect(string $variable): Connection
    {
        $url = $_SERVER[$variable] ?? null;
        if (!is_string($url) || '' === $url) {
            throw new RuntimeException($variable . ' is not set; run the tests through make test.');
        }

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }
}
