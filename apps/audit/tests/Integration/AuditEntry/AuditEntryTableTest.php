<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditEntry;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Persistence\Schema\TenantSchemaGuard;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The audit log of the tenants: monthly partitions under row-level security, which the app and system roles can only
 * read and append to.
 */
#[CoversNothing]
final class AuditEntryTableTest extends KernelTestCase
{
    private const string ACTOR = 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a';
    private const string FUTURE_DAY = '2099-03-17';
    private const string FUTURE_PARTITION = 'audit_entry_2099_03';
    private const string STRAY_PARTITION = 'audit_entry_2099_06';
    private const string CONCURRENT_PARTITION = 'audit_entry_2099_07';
    private const int WAIT_SECONDS = 30;

    public function testTheMigrationCreatesThePartitionsOfTheCurrentAndTheNextMonth(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $current = [self::partitionOf($now), self::partitionOf($now->modify('first day of next month'))];
        // The migration ran in the last month, in a run that crossed midnight UTC at its end.
        $previous = [self::partitionOf($now->modify('first day of last month')), self::partitionOf($now)];

        self::assertContains($this->partitions(), [$current, $previous]);
    }

    public function testAnEntryLandsInThePartitionOfItsMonth(): void
    {
        $tenant = new Ulid();
        [$first, $second] = $this->firstPartitions();
        $start = DateTimeImmutable::createFromFormat('!Y_m', substr($first, strlen('audit_entry_')), new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $start);
        $next = $start->modify('first day of next month');
        $entries = [
            'the first second of a month' => [$first, $start],
            'the last second of a month' => [$first, $next->modify('-1 second')],
            'the first second of the next month' => [$second, $next],
        ];

        foreach ($entries as $label => [$expected, $occurredAt]) {
            self::assertSame($expected, $this->partitionOfEntry($tenant, $this->insert($tenant, $occurredAt)), $label);
        }
    }

    public function testAnEntryOfAMonthWithoutAPartitionIsRefused(): void
    {
        $tenant = new Ulid();

        $this->assertRefused('23514', fn(): Ulid => $this->insert($tenant, new DateTimeImmutable('2001-01-01T00:00:00Z')), 'an entry without a partition');
    }

    public function testATenantSeesAndAppendsOnlyItsOwnEntries(): void
    {
        $tenant = new Ulid();
        $other = new Ulid();
        $id = $this->insert($tenant, $this->now());
        $partition = $this->partitionOfEntry($tenant, $id);

        self::assertSame([$id->toRfc4122()], $this->ids($tenant, 'audit_entry'));
        self::assertSame([$id->toRfc4122()], $this->ids($tenant, $partition));
        self::assertSame([], $this->ids($other, 'audit_entry'));
        self::assertSame([], $this->ids($other, $partition));
        self::assertSame([], $this->outsideTenants(fn(): array => $this->tenantConnection()->fetchFirstColumn('SELECT id FROM audit_entry')));
        $this->assertRefused('42501', fn(): mixed => $this->inTenant($other, fn(): int|string => $this->tenantConnection()->insert('audit_entry', $this->row($tenant, $this->now()))), 'an entry of another tenant');
        $this->assertRefused('42501', fn(): mixed => $this->inTenant($other, fn(): int|string => $this->tenantConnection()->insert($partition, $this->row($tenant, $this->now()))), 'an entry of another tenant in a partition');
        $this->assertRefused('42501', fn(): mixed => $this->outsideTenants(fn(): int|string => $this->tenantConnection()->insert('audit_entry', $this->row($tenant, $this->now()))), 'an entry outside every tenant');
        self::assertSame([$id->toRfc4122()], $this->ids($tenant, 'audit_entry'));
    }

    public function testTheAppRoleCannotChangeDeleteOrTruncateAnEntry(): void
    {
        $tenant = new Ulid();
        $id = $this->insert($tenant, $this->now());
        $partition = $this->partitionOfEntry($tenant, $id);

        foreach (['audit_entry', $partition] as $table) {
            $attempts = [
                'update' => fn(): int|string => $this->tenantConnection()->update($table, ['action' => 'changed'], ['id' => $id->toRfc4122()]),
                'delete' => fn(): int|string => $this->tenantConnection()->delete($table, ['id' => $id->toRfc4122()]),
                'truncate' => fn(): int|string => $this->tenantConnection()->executeStatement('TRUNCATE ' . $table),
            ];
            foreach ($attempts as $name => $attempt) {
                $this->assertRefused('42501', fn(): mixed => $this->inTenant($tenant, $attempt), $name . ' ' . $table . ' as the app role');
            }
        }
        self::assertSame([$id->toRfc4122()], $this->ids($tenant, 'audit_entry'));
    }

    public function testTheSystemRoleReadsEveryTenantButCannotChangeDeleteOrTruncateAnEntry(): void
    {
        $tenant = new Ulid();
        $id = $this->insert($tenant, $this->now());
        $partition = $this->partitionOfEntry($tenant, $id);
        $system = self::connect('DATABASE_SYSTEM_URL');
        try {
            self::assertSame([$id->toRfc4122()], $system->fetchFirstColumn('SELECT id FROM audit_entry WHERE tenant_id = ?', [$tenant->toRfc4122()]));
            foreach (['audit_entry', $partition] as $table) {
                $attempts = [
                    'update' => static fn(): int|string => $system->update($table, ['action' => 'changed'], ['id' => $id->toRfc4122()]),
                    'delete' => static fn(): int|string => $system->delete($table, ['id' => $id->toRfc4122()]),
                    'truncate' => static fn(): int|string => $system->executeStatement('TRUNCATE ' . $table),
                ];
                foreach ($attempts as $name => $attempt) {
                    $this->assertRefused('42501', $attempt, $name . ' ' . $table . ' as the system role');
                }
            }
        } finally {
            $system->close();
        }
        self::assertSame([$id->toRfc4122()], $this->ids($tenant, 'audit_entry'));
    }

    public function testTheAppAndSystemRolesMayOnlyReadAndAppendOnTheTableAndEveryPartition(): void
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        try {
            foreach (['audit_entry', ...$this->partitions()] as $table) {
                foreach (['audit_app', 'audit_system'] as $role) {
                    $privileges = [];
                    foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'] as $privilege) {
                        if (true === $owner->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, $table, $privilege])) {
                            $privileges[] = $privilege;
                        }
                    }
                    self::assertSame(['SELECT', 'INSERT'], $privileges, $role . ' on ' . $table);
                }
            }
        } finally {
            $owner->close();
        }
    }

    public function testADuplicateOfASourceEventIsRefused(): void
    {
        $tenant = new Ulid();
        $source = new Ulid();
        $occurredAt = $this->now();
        $this->insert($tenant, $occurredAt, $source);

        $this->assertRefused('23505', fn(): Ulid => $this->insert($tenant, $occurredAt, $source), 'a second entry of a source event');
        self::assertCount(1, $this->ids($tenant, 'audit_entry'));
    }

    public function testTheOwnerCreatesTheProtectedPartitionOfAMonthOnceAndNobodyElseMayCallTheFunction(): void
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        try {
            // UTC+14: the months of the partition stay those of UTC.
            $owner->executeStatement("SET timezone = 'Pacific/Kiritimati'");
            self::assertSame(self::FUTURE_PARTITION, $owner->fetchOne('SELECT audit_entry_create_partition(?)', [self::FUTURE_DAY]));
            self::assertSame(self::FUTURE_PARTITION, $owner->fetchOne('SELECT audit_entry_create_partition(?)', ['2099-03-31']), 'the partition exists already');
            self::assertSame([true, true], $owner->fetchNumeric('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', [self::FUTURE_PARTITION]));
            self::assertSame(5, $owner->fetchOne('SELECT count(*) FROM pg_index WHERE indrelid = ?::regclass', [self::FUTURE_PARTITION]), 'the primary key, the unique index and the three indexes of the parent');
            $exceptions = file_get_contents(dirname(__DIR__, 3) . '/config/tenant-schema.json');
            self::assertIsString($exceptions);
            self::assertSame([], new TenantSchemaGuard($owner)->violations($exceptions));
            foreach (['audit_app', 'audit_system'] as $role) {
                self::assertSame(['SELECT', 'INSERT'], array_values(array_filter(
                    ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'],
                    static fn(string $privilege): bool => true === $owner->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, self::FUTURE_PARTITION, $privilege]),
                )), $role);
                self::assertFalse($owner->fetchOne("SELECT has_function_privilege(?, 'audit_entry_create_partition(date)', 'EXECUTE')", [$role]), $role);
            }

            $tenant = new Ulid();
            $this->insert($tenant, new DateTimeImmutable('2099-03-01T00:00:00Z'));
            $this->insert($tenant, new DateTimeImmutable('2099-03-31T23:59:59Z'));
            $this->assertRefused('23514', fn(): Ulid => $this->insert($tenant, new DateTimeImmutable('2099-02-28T23:59:59Z')), 'the month before');
            $this->assertRefused('23514', fn(): Ulid => $this->insert($tenant, new DateTimeImmutable('2099-04-01T00:00:00Z')), 'the month after');
            self::assertCount(2, $this->ids($tenant, self::FUTURE_PARTITION));
            $this->assertRefused('42501', fn(): mixed => $this->inTenant($tenant, fn(): mixed => $this->tenantConnection()->fetchOne('SELECT audit_entry_create_partition(?)', ['2099-05-01'])), 'the app role calls the function');
        } finally {
            $owner->executeStatement('DROP TABLE IF EXISTS ' . self::FUTURE_PARTITION);
            $owner->close();
        }
    }

    public function testATableOfThePartitionNameThatIsNoPartitionIsRefused(): void
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        try {
            $owner->executeStatement('CREATE TABLE ' . self::STRAY_PARTITION . ' (id uuid)');

            $this->assertRefused('P0001', static fn(): mixed => $owner->fetchOne('SELECT audit_entry_create_partition(?)', ['2099-06-15']), 'a table that is no partition');
            self::assertSame(0, $owner->fetchOne('SELECT count(*) FROM pg_inherits WHERE inhrelid = ?::regclass', [self::STRAY_PARTITION]));
        } finally {
            $owner->executeStatement('DROP TABLE IF EXISTS ' . self::STRAY_PARTITION);
            $owner->close();
        }
    }

    public function testACallDuringTheCreationOfThePartitionWaitsForItAndReturnsIt(): void
    {
        $first = self::connect('MIGRATIONS_DATABASE_URL');
        $caller = null;
        try {
            $first->beginTransaction();
            self::assertSame(self::CONCURRENT_PARTITION, $first->fetchOne('SELECT audit_entry_create_partition(?)', ['2099-07-15']));
            $caller = self::startCreatePartition('2099-07-20');
            self::assertTrue(self::blocksAnotherSession($first), 'the second call waits for the first');
            $first->commit();
            $output = self::finish($caller);
            $caller = null;

            self::assertSame(self::CONCURRENT_PARTITION, $output);
        } finally {
            if ($first->isTransactionActive()) {
                $first->rollBack();
            }
            if (null !== $caller) {
                self::finish($caller);
            }
            $first->executeStatement('DROP TABLE IF EXISTS ' . self::CONCURRENT_PARTITION);
            $first->close();
        }
    }

    private function insert(Ulid $tenant, DateTimeImmutable $occurredAt, ?Ulid $source = null): Ulid
    {
        $row = $this->row($tenant, $occurredAt, $source);
        $this->inTenant($tenant, fn(): int|string => $this->tenantConnection()->insert('audit_entry', $row));

        return Ulid::fromString($row['id']);
    }

    /**
     * @return array{tenant_id: string, id: string, occurred_at: string, source_event_id: string, actor: string, on_behalf_of: null, action: string, resource_type: string, resource_id: string, before_values: string, after_values: string, trace_id: string}
     */
    private function row(Ulid $tenant, DateTimeImmutable $occurredAt, ?Ulid $source = null): array
    {
        return [
            'tenant_id' => $tenant->toRfc4122(),
            'id' => new Ulid()->toRfc4122(),
            'occurred_at' => $occurredAt->format(DATE_RFC3339),
            'source_event_id' => ($source ?? new Ulid())->toRfc4122(),
            'actor' => self::ACTOR,
            'on_behalf_of' => null,
            'action' => 'renamed',
            'resource_type' => 'identity.tenant',
            'resource_id' => $tenant->toRfc4122(),
            'before_values' => '{"name": "Rose garden"}',
            'after_values' => '{"name": "Herb garden"}',
            'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736',
        ];
    }

    /**
     * @return list<string>
     */
    private function ids(Ulid $tenant, string $table): array
    {
        return array_map(
            static fn(mixed $id): string => is_string($id) ? $id : throw new RuntimeException('Expected an id.'),
            $this->inTenant($tenant, fn(): array => $this->tenantConnection()->fetchFirstColumn('SELECT id FROM ' . $table . ' ORDER BY id')),
        );
    }

    private function partitionOfEntry(Ulid $tenant, Ulid $id): string
    {
        $partition = $this->inTenant($tenant, fn(): mixed => $this->tenantConnection()->fetchOne('SELECT tableoid::regclass::text FROM audit_entry WHERE id = ?', [$id->toRfc4122()]));

        return is_string($partition) ? $partition : throw new RuntimeException('Expected the entry in a partition.');
    }

    /**
     * The partitions of audit_entry, in the order of their months.
     *
     * @return list<string>
     */
    private function partitions(): array
    {
        $owner = self::connect('MIGRATIONS_DATABASE_URL');
        try {
            $names = $owner->fetchFirstColumn("SELECT inhrelid::regclass::text FROM pg_inherits WHERE inhparent = 'audit_entry'::regclass ORDER BY 1");
        } finally {
            $owner->close();
        }

        return array_map(static fn(mixed $name): string => is_string($name) ? $name : throw new RuntimeException('Expected a partition.'), $names);
    }

    /**
     * The partitions of the two earliest months, which the migration created.
     *
     * @return array{string, string}
     */
    private function firstPartitions(): array
    {
        $partitions = $this->partitions();
        if (!isset($partitions[0], $partitions[1])) {
            throw new RuntimeException('Expected the partitions of two months.');
        }

        return [$partitions[0], $partitions[1]];
    }

    /**
     * @return array{process: resource, stdout: resource}
     */
    private static function startCreatePartition(string $day): array
    {
        $script = dirname(__DIR__, 2) . '/Fixture/AuditEntry/create-partition.php';
        $environment = ['APP_ENV' => 'test'] + getenv();
        $process = proc_open([PHP_BINARY, $script, $day], [1 => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($process) || !is_resource($pipes[1] ?? null)) {
            throw new RuntimeException('The second caller did not start.');
        }

        return ['process' => $process, 'stdout' => $pipes[1]];
    }

    /**
     * @param array{process: resource, stdout: resource} $caller
     */
    private static function finish(array $caller): string
    {
        $output = (string) stream_get_contents($caller['stdout']);
        fclose($caller['stdout']);
        proc_close($caller['process']);

        return $output;
    }

    private static function blocksAnotherSession(Connection $connection): bool
    {
        $deadline = time() + self::WAIT_SECONDS;
        do {
            $blocked = $connection->fetchOne('SELECT count(*) FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))');
            if (is_int($blocked) && 0 < $blocked) {
                return true;
            }
            usleep(50_000);
        } while (time() < $deadline);

        return false;
    }

    private static function partitionOf(DateTimeImmutable $day): string
    {
        return 'audit_entry_' . $day->format('Y_m');
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function assertRefused(string $sqlState, callable $attempt, string $message): void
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
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(Ulid $tenant, callable $work): mixed
    {
        $context = $this->service(TenantContext::class);
        $context->reset();
        $context->enter($tenant);
        try {
            return $this->service(TenantTransaction::class)->run($work);
        } finally {
            $context->reset();
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function outsideTenants(callable $work): mixed
    {
        $context = $this->service(TenantContext::class);
        $context->reset();
        $context->enterTenantLess('The audit entry test', 'It shows that no entry belongs to no tenant.');
        try {
            return $this->service(TenantTransaction::class)->run($work);
        } finally {
            $context->reset();
        }
    }

    private function tenantConnection(): Connection
    {
        return $this->service(Connection::class);
    }

    private static function connect(string $variable): Connection
    {
        $url = $_SERVER[$variable] ?? null;
        if (!is_string($url) || '' === $url) {
            throw new RuntimeException($variable . ' is not set; run the tests through make test.');
        }

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
