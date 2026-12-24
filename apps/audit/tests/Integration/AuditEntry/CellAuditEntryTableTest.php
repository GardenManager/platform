<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditEntry;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The table of the audit log of the cell, of the migrations, on PostgreSQL: its policy shows an entry outside every tenant
 * only, on the table and on each partition, and nobody but its owner changes one or creates a partition.
 */
#[CoversNothing]
final class CellAuditEntryTableTest extends TestCase
{
    private const array PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'];

    private Connection $app;
    private Connection $owner;
    private string $partition;

    protected function setUp(): void
    {
        $this->app = self::connect('DATABASE_URL');
        $this->owner = self::connect('MIGRATIONS_DATABASE_URL');
        $this->partition = 'cell_audit_entry_' . self::now()->format('Y_m');
    }

    protected function tearDown(): void
    {
        $this->app->close();
        $this->owner->close();
    }

    public function testNoTenantSeesAnEntryOfTheCellInTheTableOrItsPartition(): void
    {
        $id = StoredAuditEntries::addAll(null, [[self::now(), []]])[0] ?? self::fail('No entry was appended.');

        foreach (['cell_audit_entry', $this->partition] as $table) {
            foreach (['app' => $this->app, 'owner' => $this->owner] as $role => $connection) {
                $read = static fn(): array => $connection->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE id = ?', [$id->toRfc4122()]);
                self::assertSame([$id->toRfc4122()], self::inside($connection, null, $read), sprintf('%s outside every tenant as the %s role', $table, $role));
                self::assertSame([], self::inside($connection, new Ulid(), $read), sprintf('%s inside a tenant as the %s role', $table, $role));
            }
        }
    }

    public function testNoTenantAppendsAnEntryToTheCell(): void
    {
        foreach (['cell_audit_entry', $this->partition] as $table) {
            self::assertRefused('42501', fn(): mixed => self::inside($this->app, new Ulid(), fn(): int|string => $this->app->insert($table, self::row())), $table);
            self::assertSame(1, self::inside($this->app, null, fn(): int|string => $this->app->insert($table, self::row())), $table);
        }
    }

    public function testTheAppAndTheSystemRoleOnlyReadAndAppend(): void
    {
        foreach (['cell_audit_entry', $this->partition] as $table) {
            foreach (['audit_app', 'audit_system'] as $role) {
                self::assertSame(['SELECT', 'INSERT'], array_values(array_filter(
                    self::PRIVILEGES,
                    fn(string $privilege): bool => true === $this->owner->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, $table, $privilege]),
                )), $role . ' on ' . $table);
            }
            self::assertSame([true, true], $this->owner->fetchNumeric('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]), $table);
        }
        self::assertRefused('42501', fn(): mixed => $this->app->fetchOne("SELECT cell_audit_entry_create_partition('2099-03-17')"), 'creating a partition as the app role');
    }

    public function testAnEventHasOneEntryAndAMonthWithoutAPartitionNone(): void
    {
        $row = self::row();
        self::inside($this->app, null, fn(): int|string => $this->app->insert('cell_audit_entry', $row));

        self::assertRefused('23505', fn(): mixed => self::inside($this->app, null, fn(): int|string => $this->app->insert('cell_audit_entry', ['id' => new Ulid()->toRfc4122()] + $row)), 'a second entry of the event');
        self::assertRefused('23514', fn(): mixed => self::inside($this->app, null, fn(): int|string => $this->app->insert('cell_audit_entry', ['occurred_at' => '2001-01-01T00:00:00Z'] + self::row())), 'a month without a partition');
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private static function inside(Connection $connection, ?Ulid $tenant, callable $work): mixed
    {
        return $connection->transactional(static function () use ($connection, $tenant, $work): mixed {
            $connection->executeStatement("SELECT set_config('app.tenant_id', ?, true)", [$tenant?->toRfc4122() ?? '']);

            return $work();
        });
    }

    private static function assertRefused(string $sqlState, callable $attempt, string $message): void
    {
        try {
            $attempt();
        } catch (DriverException $exception) {
            self::assertSame($sqlState, $exception->getSQLState(), $message);

            return;
        }
        self::fail('Not refused: ' . $message);
    }

    /**
     * @return array<string, string>
     */
    private static function row(): array
    {
        return [
            'id' => new Ulid()->toRfc4122(),
            'occurred_at' => self::now()->format(DATE_RFC3339),
            'source_event_id' => new Ulid()->toRfc4122(),
            'actor' => StoredAuditEntries::ACTOR,
            'action' => 'create',
            'resource_type' => 'identity.organization',
            'resource_id' => new Ulid()->toRfc4122(),
            'trace_id' => StoredAuditEntries::TRACE_ID,
        ];
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function connect(string $variable): Connection
    {
        $url = $_SERVER[$variable] ?? null;
        self::assertIsString($url, $variable . ' is not set; run the tests through make test.');

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }
}
