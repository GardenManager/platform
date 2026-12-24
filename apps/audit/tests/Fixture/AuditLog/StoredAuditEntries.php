<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use LogicException;
use RuntimeException;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;

/**
 * Appends entries to the audit log of the test database as the system role, committed at once, as the consumer would
 * record them: each with an id of its own and a time to the second.
 *
 * @phpstan-type Values array{actor?: string, on_behalf_of?: string|null, action?: string, resource_type?: string, resource_id?: AbstractUid|null, before?: array<string, mixed>|null, after?: array<string, mixed>|null, trace_id?: string}
 */
final class StoredAuditEntries
{
    public const string ACTOR = 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a';
    public const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    /**
     * Appends an entry of the tenant at $occurredAt and gives its id.
     *
     * @param Values $values
     */
    public static function add(Ulid $tenantId, DateTimeImmutable $occurredAt, array $values = []): Ulid
    {
        return self::addAll($tenantId, [[$occurredAt, $values]])[0] ?? throw new LogicException('The entry was not appended.');
    }

    /**
     * Appends the entries of the tenant, or for null of the cell, each at its time, in one transaction, and gives their ids
     * in the same order.
     *
     * @param list<array{DateTimeImmutable, Values}> $entries
     *
     * @return list<Ulid>
     */
    public static function addAll(?Ulid $tenantId, array $entries): array
    {
        $system = self::connect();
        try {
            return $system->transactional(static function (Connection $system) use ($tenantId, $entries): array {
                $ids = [];
                foreach ($entries as [$occurredAt, $values]) {
                    $id = new Ulid();
                    $system->insert(null === $tenantId ? 'cell_audit_entry' : 'audit_entry', (null === $tenantId ? [] : ['tenant_id' => $tenantId->toRfc4122()]) + [
                        'id' => $id->toRfc4122(),
                        'occurred_at' => $occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s+00'),
                        'source_event_id' => new Ulid()->toRfc4122(),
                        'actor' => $values['actor'] ?? self::ACTOR,
                        'on_behalf_of' => $values['on_behalf_of'] ?? null,
                        'action' => $values['action'] ?? 'update',
                        'resource_type' => $values['resource_type'] ?? 'identity.tenant',
                        'resource_id' => (array_key_exists('resource_id', $values) ? $values['resource_id'] : $tenantId)?->toRfc4122(),
                        'before_values' => self::json(array_key_exists('before', $values) ? $values['before'] : ['status' => 'active']),
                        'after_values' => self::json(array_key_exists('after', $values) ? $values['after'] : ['status' => 'suspended']),
                        'trace_id' => $values['trace_id'] ?? self::TRACE_ID,
                    ]);
                    $ids[] = $id;
                }

                return $ids;
            });
        } finally {
            $system->close();
        }
    }

    /**
     * The first second of the month in UTC that is $months from now.
     */
    public static function month(int $months = 0): DateTimeImmutable
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $now->setDate((int) $now->format('Y'), (int) $now->format('n') + $months, 1)->setTime(0, 0);
    }

    /**
     * @param array<string, mixed>|null $values
     */
    private static function json(?array $values): ?string
    {
        return null === $values ? null : json_encode($values, JSON_THROW_ON_ERROR);
    }

    private static function connect(): Connection
    {
        $url = $_SERVER['DATABASE_SYSTEM_URL'] ?? null;
        if (!is_string($url) || '' === $url) {
            throw new RuntimeException('DATABASE_SYSTEM_URL is not set; run the tests through make test.');
        }

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }
}
