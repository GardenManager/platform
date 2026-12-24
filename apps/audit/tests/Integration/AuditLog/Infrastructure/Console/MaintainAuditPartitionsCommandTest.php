<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Console;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Infrastructure\Console\MaintainAuditPartitionsCommand;
use GardenManager\Audit\AuditLog\Infrastructure\Observability\AuditPartitionMetrics;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Persistence\Schema\TenantSchemaGuard;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;

/**
 * The partition job on the test database, as the owner role: it keeps the months ahead, drops the months past the
 * retention, records and logs each change, and changes nothing in a dry run, as another role or with invalid settings.
 * Each test starts from partitions of its own and restores those of the other tests afterwards.
 */
#[CoversClass(MaintainAuditPartitionsCommand::class)]
final class MaintainAuditPartitionsCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const array SETTINGS = ['AUDIT_PARTITIONS_AHEAD_MONTHS', 'AUDIT_RETENTION_MONTHS', 'DATABASE_URL'];
    private const string ACTOR = 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a';
    private const string TRACE_ID = '/^[0-9a-f]{32}$/D';

    private Connection $owner;
    /**
     * @var list<string>
     */
    private array $partitionsBefore;
    /**
     * @var list<string>
     */
    private array $cellPartitionsBefore;
    /**
     * @var array<string, array{server: mixed, env: mixed}>
     */
    private array $settingsBefore = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->settingsBefore[$name] = ['server' => $_SERVER[$name] ?? null, 'env' => $_ENV[$name] ?? null];
        }
        $this->owner = self::connect(self::url('MIGRATIONS_DATABASE_URL'));
        $this->partitionsBefore = AuditLogTables::partitions();
        $this->cellPartitionsBefore = AuditLogTables::partitions(PartitionedLog::Cell);
        $this->owner->executeStatement('DELETE FROM audit_partition_change');
        self::setting('AUDIT_RETENTION_MONTHS', '12');
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        foreach ($this->settingsBefore as $name => ['server' => $server, 'env' => $env]) {
            self::setting($name, is_string($server) ? $server : null, is_string($env) ? $env : null);
        }
        AuditLogTables::onlyPartitions(PartitionedLog::Tenants, ...$this->partitionsBefore);
        AuditLogTables::onlyPartitions(PartitionedLog::Cell, ...$this->cellPartitionsBefore);
        $this->owner->executeStatement('DELETE FROM audit_partition_change');
        $this->owner->close();
        parent::tearDown();
    }

    public function testOnlyTheCurrentMonthGetsTheMonthsAheadAndASecondRunChangesNothing(): void
    {
        self::mockTime('2098-11-20 08:30:00 UTC');
        $this->onlyPartitions('audit_entry_2098_11');

        $first = $this->maintain(['--months-ahead' => '3']);

        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        self::assertSame(['audit_entry_2098_11', 'audit_entry_2098_12', 'audit_entry_2099_01', 'audit_entry_2099_02'], AuditLogTables::partitions());
        self::assertStringContainsString("Created audit_entry_2098_12.\nCreated audit_entry_2099_01.\nCreated audit_entry_2099_02.\n", $first->getDisplay());
        self::assertSame([
            ['create', 'audit_entry_2098_12', '2098-12-01', null, '2098-11-20 08:30:00+00'],
            ['create', 'audit_entry_2099_01', '2099-01-01', null, '2098-11-20 08:30:00+00'],
            ['create', 'audit_entry_2099_02', '2099-02-01', null, '2098-11-20 08:30:00+00'],
        ], $this->changes());
        $tables = $this->tables();

        $second = $this->maintain(['--months-ahead' => '3']);

        self::assertSame(Command::SUCCESS, $second->getStatusCode(), $second->getDisplay());
        self::assertSame("Every partition is in place, and none is past the retention.\n", $second->getDisplay());
        self::assertSame($tables, $this->tables(), 'the same tables, none created again');
        self::assertCount(3, $this->changes());
        $this->assertTheLogOfTheCellIsInStep();
    }

    public function testWithARetentionOf12MonthsExactlyThePartitionsOlderThan12MonthsAreDropped(): void
    {
        $this->onlyPartitions(...self::monthsFrom('2099_03', 16));
        $tenant = new Ulid();
        $expired = $this->append($tenant, '2099-05-31T23:59:59Z');
        $kept = $this->append($tenant, '2099-06-01T00:00:00Z');
        self::mockTime('2100-06-01 00:00:00 UTC');
        self::setting('AUDIT_PARTITIONS_AHEAD_MONTHS', '3');
        self::setting('AUDIT_RETENTION_MONTHS', '12');

        $tester = $this->maintain();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([...self::monthsFrom('2099_06', 13), 'audit_entry_2100_07', 'audit_entry_2100_08', 'audit_entry_2100_09'], AuditLogTables::partitions());
        self::assertStringContainsString("Dropped audit_entry_2099_03.\nDropped audit_entry_2099_04.\nDropped audit_entry_2099_05.\n", $tester->getDisplay());
        self::assertSame([
            ['create', 'audit_entry_2100_07', '2100-07-01', null, '2100-06-01 00:00:00+00'],
            ['create', 'audit_entry_2100_08', '2100-08-01', null, '2100-06-01 00:00:00+00'],
            ['create', 'audit_entry_2100_09', '2100-09-01', null, '2100-06-01 00:00:00+00'],
            ['drop', 'audit_entry_2099_03', '2099-03-01', 12, '2100-06-01 00:00:00+00'],
            ['drop', 'audit_entry_2099_04', '2099-04-01', 12, '2100-06-01 00:00:00+00'],
            ['drop', 'audit_entry_2099_05', '2099-05-01', 12, '2100-06-01 00:00:00+00'],
        ], $this->changes());
        self::assertSame([$kept], $this->entries($tenant), 'the entry of the dropped month is gone, the one of the month after stays');
        self::assertNotContains($expired, $this->entries($tenant));
        $this->assertTheLogOfTheCellIsInStep();
    }

    public function testAMonthMissingSinceTheOldestPartitionIsCreatedAndNoneBeforeIt(): void
    {
        $this->onlyPartitions('audit_entry_2100_02', 'audit_entry_2100_04', 'audit_entry_2100_06');
        self::mockTime('2100-06-15 12:00:00 UTC');
        self::setting('AUDIT_PARTITIONS_AHEAD_MONTHS', '1');

        $tester = $this->maintain();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(self::monthsFrom('2100_02', 6), AuditLogTables::partitions());
        $created = "Created audit_entry_2100_03.\nCreated audit_entry_2100_05.\nCreated audit_entry_2100_07.\n";
        self::assertSame($created . implode('', self::ofTheCell([$created])), $tester->getDisplay());
        $this->assertTheLogOfTheCellIsInStep();
        self::assertSame(['audit_entry_2100_03', 'audit_entry_2100_05', 'audit_entry_2100_07'], array_column($this->changes(), 1));
    }

    public function testADryRunListsThePartitionsToCreateAndDropAndChangesNothing(): void
    {
        $this->onlyPartitions(...self::monthsFrom('2099_03', 16));
        self::mockTime('2100-06-01 00:00:00 UTC');
        $tables = $this->tables();
        $metrics = RecordedMetrics::start();
        try {
            $tester = $this->maintain(['--dry-run' => true, '--months-ahead' => '3']);

            self::assertSame(0, $metrics->last(AuditPartitionMetrics::AHEAD));
            self::assertSame(new DateTimeImmutable('2100-06-01T00:00:00Z')->getTimestamp(), $metrics->last(AuditPartitionMetrics::NEWEST));
        } finally {
            $metrics->stop();
        }

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $planned = implode("\n", [
            'Would create audit_entry_2100_07.',
            'Would create audit_entry_2100_08.',
            'Would create audit_entry_2100_09.',
            'Would drop audit_entry_2099_03.',
            'Would drop audit_entry_2099_04.',
            'Would drop audit_entry_2099_05.',
        ]) . "\n";
        self::assertSame($planned . implode('', self::ofTheCell([$planned])), $tester->getDisplay());
        self::assertSame($tables, $this->tables(), 'the same tables');
        self::assertSame([], $this->changes());
        self::assertSame([], CapturedLog::messages('notice'));
    }

    public function testEachChangeIsLoggedAndRecordedInTheTraceOfTheRunAndTheMetricsShowTheReach(): void
    {
        self::mockTime('2098-11-20 08:30:00 UTC');
        $this->onlyPartitions('audit_entry_2097_10', 'audit_entry_2098_11');
        $spans = RecordedSpans::start();
        $metrics = RecordedMetrics::start();
        try {
            $tester = $this->maintain(['--months-ahead' => '2']);
            $run = array_values(array_filter($spans->spans(), static fn(SpanDataInterface $span): bool => 'audit:partitions:maintain' === $span->getName()));
            $ahead = $metrics->last(AuditPartitionMetrics::AHEAD);
            $newest = $metrics->last(AuditPartitionMetrics::NEWEST);
        } finally {
            $metrics->stop();
            $spans->stop();
        }

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertCount(1, $run);
        $traceId = $run[0]->getTraceId();
        self::assertMatchesRegularExpression(self::TRACE_ID, $traceId);
        self::assertSame(array_fill(0, 6, $traceId), $this->owner->fetchFirstColumn('SELECT trace_id FROM audit_partition_change ORDER BY id'));
        $logged = array_values(array_filter(CapturedLog::records(), static fn(array $record): bool => 'notice' === ($record['level'] ?? null)));
        $messages = [
            'Created the audit log partition audit_entry_2098_12.',
            'Created the audit log partition audit_entry_2099_01.',
            'Dropped the audit log partition audit_entry_2097_10, past the retention of 12 months.',
        ];
        self::assertSame([...$messages, ...self::ofTheCell($messages)], array_column($logged, 'message'));
        self::assertSame(array_fill(0, 6, $traceId), array_column($logged, 'trace_id'));
        self::assertSame(['2098-12', '2099-01', '2097-10', '2098-12', '2099-01', '2097-10'], array_map(static fn(array $record): mixed => is_array($record['context'] ?? null) ? $record['context']['month'] ?? null : null, $logged));
        self::assertSame(2, $ahead);
        self::assertSame(new DateTimeImmutable('2099-01-01T00:00:00Z')->getTimestamp(), $newest);
    }

    public function testALogWithoutAPartitionThatTheOtherOneHasGetsItAndTheReachIsThatOfBoth(): void
    {
        self::mockTime('2098-11-20 08:30:00 UTC');
        $this->onlyPartitions('audit_entry_2098_11', 'audit_entry_2098_12');
        AuditLogTables::onlyPartitions(PartitionedLog::Cell, 'cell_audit_entry_2098_11');
        $metrics = RecordedMetrics::start();
        try {
            $this->maintain(['--dry-run' => true, '--months-ahead' => '1']);
            $before = $metrics->last(AuditPartitionMetrics::AHEAD);
            $tester = $this->maintain(['--months-ahead' => '1']);
            $after = $metrics->last(AuditPartitionMetrics::AHEAD);
        } finally {
            $metrics->stop();
        }

        self::assertSame("Created cell_audit_entry_2098_12.\n", $tester->getDisplay());
        self::assertSame([0, 1], [$before, $after]);
        self::assertSame([], $this->changes());
        self::assertSame(['cell_audit_entry_2098_12'], array_column($this->changes(PartitionedLog::Cell), 1));
    }

    public function testAChangeThatWaitsTooLongForItsLockFailsTheRunAndChangesNothing(): void
    {
        self::mockTime('2098-11-20 08:30:00 UTC');
        $this->onlyPartitions('audit_entry_2097_10', 'audit_entry_2098_11');
        // Nothing to change in the log of the cell.
        AuditLogTables::onlyPartitions(PartitionedLog::Cell, 'cell_audit_entry_2098_11', 'cell_audit_entry_2098_12');
        $tables = $this->tables();
        $reader = self::connect(self::url('MIGRATIONS_DATABASE_URL'));
        try {
            $reader->beginTransaction();
            // A long read of the audit log, which a new or dropped partition has to wait for.
            $reader->executeStatement('LOCK TABLE audit_entry IN ACCESS SHARE MODE');
            $started = microtime(true);
            $blocked = $this->maintain(['--months-ahead' => '1']);
            $waited = microtime(true) - $started;
        } finally {
            $reader->rollBack();
            $reader->close();
        }

        self::assertSame(Command::FAILURE, $blocked->getStatusCode());
        self::assertStringContainsString('Failed to create audit_entry_2098_12: ', $blocked->getErrorOutput());
        self::assertStringContainsString('Failed to drop audit_entry_2097_10: ', $blocked->getErrorOutput());
        self::assertStringContainsString('lock timeout', $blocked->getErrorOutput());
        self::assertGreaterThan(9.5, $waited, 'each change waits 5 s');
        self::assertLessThan(30.0, $waited);
        self::assertSame($tables, $this->tables());
        self::assertSame([], $this->changes());
        self::assertSame([
            'The audit log partition audit_entry_2098_12 could not be changed; the next run tries again.',
            'The audit log partition audit_entry_2097_10 could not be changed; the next run tries again.',
        ], CapturedLog::messages('error'));

        $released = $this->maintain(['--months-ahead' => '1']);

        self::assertSame(Command::SUCCESS, $released->getStatusCode(), $released->getDisplay());
        self::assertSame(['audit_entry_2098_11', 'audit_entry_2098_12'], AuditLogTables::partitions());
    }

    public function testARunWaitsForAnotherRunToChangeThePartitions(): void
    {
        self::mockTime('2098-11-20 08:30:00 UTC');
        $this->onlyPartitions('audit_entry_2098_11');
        $other = self::connect(self::url('MIGRATIONS_DATABASE_URL'));
        try {
            $other->beginTransaction();
            // The lock another run holds while it changes a partition.
            $other->fetchOne("SELECT pg_advisory_xact_lock(hashtext('audit_entry partitions'))");
            $blocked = $this->maintain(['--months-ahead' => '1']);
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertSame(Command::FAILURE, $blocked->getStatusCode());
        self::assertStringContainsString('Failed to create audit_entry_2098_12: ', $blocked->getErrorOutput());
        self::assertStringContainsString('lock timeout', $blocked->getErrorOutput());
        self::assertSame(['audit_entry_2098_11'], AuditLogTables::partitions());
        self::assertSame([], $this->changes());
    }

    public function testThePartitionsItCreatesPassTheTenantSchemaGuardAndTheAppRoleOnlyReadsAndAppendsInThem(): void
    {
        self::mockTime('2098-11-20 08:30:00 UTC');
        $this->onlyPartitions('audit_entry_2098_11');

        $tester = $this->maintain(['--months-ahead' => '3']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $exceptions = file_get_contents(dirname(__DIR__, 5) . '/config/tenant-schema.json');
        self::assertIsString($exceptions);
        self::assertSame([], new TenantSchemaGuard($this->owner)->violations($exceptions));
        $tenant = new Ulid();
        $app = self::connect(self::url('DATABASE_URL'));
        try {
            foreach (['audit_entry_2098_12', 'audit_entry_2099_01', 'audit_entry_2099_02'] as $partition) {
                foreach (['audit_app', 'audit_system'] as $role) {
                    self::assertSame(['SELECT', 'INSERT'], array_values(array_filter(
                        ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'],
                        fn(string $privilege): bool => true === $this->owner->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, $partition, $privilege]),
                    )), $role . ' on ' . $partition);
                }
                $id = $this->append($tenant, substr($partition, strlen('audit_entry_'), 4) . '-' . substr($partition, -2) . '-15T12:00:00Z');
                self::assertSame($partition, self::inTenant($app, $tenant, static fn(): mixed => $app->fetchOne('SELECT tableoid::regclass::text FROM audit_entry WHERE id = ?', [$id])));
                foreach ([$partition, 'audit_entry'] as $table) {
                    self::assertRefused('42501', static fn(): mixed => self::inTenant($app, $tenant, static fn(): int|string => $app->executeStatement('UPDATE ' . $table . " SET action = 'update' WHERE id = ?", [$id])), 'update ' . $table);
                    self::assertRefused('42501', static fn(): mixed => self::inTenant($app, $tenant, static fn(): int|string => $app->executeStatement('DELETE FROM ' . $table . ' WHERE id = ?', [$id])), 'delete ' . $table);
                }
            }
        } finally {
            $app->close();
        }
        self::assertCount(3, $this->entries($tenant));
    }

    public function testOnlyTheOwnerWritesTheRecordOfThePartitionsAndTheOtherRolesReadIt(): void
    {
        foreach (['audit_app', 'audit_system'] as $role) {
            self::assertSame(['SELECT'], array_values(array_filter(
                ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'MAINTAIN'],
                fn(string $privilege): bool => true === $this->owner->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$role, 'audit_partition_change', $privilege]),
            )), $role);
        }
    }

    /**
     * The partitions of the log of the cell are those of the log of the tenants, and so are their recorded changes.
     */
    private function assertTheLogOfTheCellIsInStep(): void
    {
        self::assertSame(self::ofTheCell(AuditLogTables::partitions()), AuditLogTables::partitions(PartitionedLog::Cell));
        $mirrored = array_map(static fn(array $change): array => [$change[0], implode('', self::ofTheCell([$change[1]])), $change[2], $change[3], $change[4]], $this->changes());
        self::assertSame($mirrored, $this->changes(PartitionedLog::Cell));
    }

    /**
     * @param array<string, string>      $settings
     * @param array<string, string|bool> $input
     */
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '0'], [], 'AUDIT_RETENTION_MONTHS must be a whole number of months, at least 1, not "0".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '-12'], [], 'AUDIT_RETENTION_MONTHS must be a whole number of months, at least 1, not "-12".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => 'twelve'], [], 'AUDIT_RETENTION_MONTHS must be a whole number of months, at least 1, not "twelve".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '1.5'], [], 'AUDIT_RETENTION_MONTHS must be a whole number of months, at least 1, not "1.5".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => ''], [], 'Set AUDIT_RETENTION_MONTHS.'])]
    #[TestWith([[], [], 'Set AUDIT_RETENTION_MONTHS.'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '0'], ['--dry-run' => true], 'AUDIT_RETENTION_MONTHS must be a whole number of months, at least 1, not "0".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '12'], [], 'Set AUDIT_PARTITIONS_AHEAD_MONTHS or pass --months-ahead.'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '12', 'AUDIT_PARTITIONS_AHEAD_MONTHS' => '0'], [], 'AUDIT_PARTITIONS_AHEAD_MONTHS must be a whole number of months from 1 to 24, not "0".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '12', 'AUDIT_PARTITIONS_AHEAD_MONTHS' => '1200'], [], 'AUDIT_PARTITIONS_AHEAD_MONTHS must be a whole number of months from 1 to 24, not "1200".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '12'], ['--months-ahead' => '25'], '--months-ahead must be a whole number of months from 1 to 24, not "25".'])]
    #[TestWith([['AUDIT_RETENTION_MONTHS' => '12'], ['--months-ahead' => '999999999'], '--months-ahead must be a whole number of months from 1 to 24, not "999999999".'])]
    public function testAnInvalidOrMissingSettingAbortsWithAnErrorAndChangesNothing(array $settings, array $input, string $error): void
    {
        self::mockTime('2100-06-01 00:00:00 UTC');
        $this->onlyPartitions(...self::monthsFrom('2099_03', 3));
        $tables = $this->tables();
        self::setting('AUDIT_PARTITIONS_AHEAD_MONTHS', null);
        self::setting('AUDIT_RETENTION_MONTHS', null);
        foreach ($settings as $name => $value) {
            self::setting($name, $value);
        }

        $tester = $this->maintain($input);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertSame($error . "\n", $tester->getErrorOutput());
        self::assertSame(['The partition job refused to run: ' . $error], CapturedLog::messages('error'));
        self::assertSame($tables, $this->tables());
        self::assertSame([], $this->changes());
    }

    public function testTheRetentionComesFromItsSettingOnly(): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessageIsOrContains('The "--retention" option does not exist.');
        $this->maintain(['--months-ahead' => '3', '--retention' => '1']);
    }

    public function testTheAppRoleIsRefusedAndChangesNothing(): void
    {
        self::mockTime('2100-06-01 00:00:00 UTC');
        $this->onlyPartitions(...self::monthsFrom('2099_03', 3));
        $tables = $this->tables();

        foreach ([[], ['--dry-run' => true]] as $options) {
            CapturedLog::clear();
            $tester = $this->maintain(['--months-ahead' => '3', ...$options], 'DATABASE_URL');

            $refusal = 'The partitions of the audit log are changed by its owner role only; connect as that role.';
            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            self::assertSame($refusal . "\n", $tester->getErrorOutput());
            self::assertSame(['The partition job refused to run: ' . $refusal], CapturedLog::messages('error'));
        }
        self::assertSame($tables, $this->tables());
        self::assertSame([], $this->changes());
    }

    /**
     * Runs the job in a kernel whose connection is the role of the URL in $connection.
     *
     * @param array<string, string|bool> $input
     */
    private function maintain(array $input = [], string $connection = 'MIGRATIONS_DATABASE_URL'): CommandTester
    {
        $url = self::url($connection);
        self::ensureKernelShutdown();
        self::setting('DATABASE_URL', $url);
        $tester = new CommandTester(new Application(self::bootKernel())->find('audit:partitions:maintain'));
        $tester->execute($input, ['capture_stderr_separately' => true]);
        self::ensureKernelShutdown();
        $before = $this->settingsBefore['DATABASE_URL'] ?? ['server' => null, 'env' => null];
        self::setting('DATABASE_URL', is_string($before['server']) ? $before['server'] : null, is_string($before['env']) ? $before['env'] : null);

        return $tester;
    }

    /**
     * Leaves exactly the partitions named, creating those that are missing, and those of the same months in the log of the
     * cell.
     */
    private function onlyPartitions(string ...$names): void
    {
        AuditLogTables::onlyPartitions(PartitionedLog::Tenants, ...$names);
        AuditLogTables::onlyPartitions(PartitionedLog::Cell, ...self::ofTheCell(array_values($names)));
    }

    /**
     * What stands for the log of the tenants in $texts, for the log of the cell.
     *
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function ofTheCell(array $texts): array
    {
        return str_replace('audit_entry_', 'cell_audit_entry_', $texts);
    }

    /**
     * The names of the partitions of $count months from the one of $first on.
     *
     * @return list<string>
     */
    private static function monthsFrom(string $first, int $count): array
    {
        $month = DateTimeImmutable::createFromFormat('!Y_m', $first);
        if (false === $month) {
            throw new RuntimeException('Expected a month: ' . $first);
        }

        return array_map(static fn(int $offset): string => 'audit_entry_' . $month->modify(sprintf('+%d months', $offset))->format('Y_m'), range(0, $count - 1));
    }

    /**
     * The tables of the schema with their oids, which a table created again does not keep.
     *
     * @return array<mixed>
     */
    private function tables(): array
    {
        return $this->owner->fetchAllKeyValue("SELECT relname, oid FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') ORDER BY relname");
    }

    /**
     * The changes recorded of the partitions of a log.
     *
     * @return list<array{string, string, string, int|null, string}>
     */
    private function changes(PartitionedLog $log = PartitionedLog::Tenants): array
    {
        $rows = $this->owner->fetchAllNumeric("SELECT action, partition_name, first_day::text, retention_months, (occurred_at AT TIME ZONE 'UTC')::text || '+00' FROM audit_partition_change WHERE partition_name ~ ('^' || ? || '_\\d') ORDER BY action, partition_name", [$log->value]);

        return array_map(static function (array $row): array {
            [$action, $partition, $day, $months, $at] = $row + [null, null, null, null, null];

            return [
                is_string($action) ? $action : throw new RuntimeException('Expected an action.'),
                is_string($partition) ? $partition : throw new RuntimeException('Expected a partition.'),
                is_string($day) ? $day : throw new RuntimeException('Expected a day.'),
                is_int($months) || null === $months ? $months : throw new RuntimeException('Expected months.'),
                is_string($at) ? $at : throw new RuntimeException('Expected a time.'),
            ];
        }, $rows);
    }

    /**
     * Appends an entry of the tenant as the app role and returns its id.
     */
    private function append(Ulid $tenant, string $occurredAt): string
    {
        $id = new Ulid()->toRfc4122();
        $app = self::connect(self::url('DATABASE_URL'));
        try {
            self::inTenant($app, $tenant, static fn(): int|string => $app->insert('audit_entry', [
                'tenant_id' => $tenant->toRfc4122(),
                'id' => $id,
                'occurred_at' => $occurredAt,
                'source_event_id' => new Ulid()->toRfc4122(),
                'actor' => self::ACTOR,
                'action' => 'create',
                'resource_type' => 'identity.tenant',
                'resource_id' => $tenant->toRfc4122(),
                'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736',
            ]));
        } finally {
            $app->close();
        }

        return $id;
    }

    /**
     * @return list<string>
     */
    private function entries(Ulid $tenant): array
    {
        $app = self::connect(self::url('DATABASE_URL'));
        try {
            $ids = self::inTenant($app, $tenant, static fn(): array => $app->fetchFirstColumn('SELECT id FROM audit_entry ORDER BY occurred_at'));
        } finally {
            $app->close();
        }

        return array_map(static fn(mixed $id): string => is_string($id) ? $id : throw new RuntimeException('Expected an id.'), $ids);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private static function inTenant(Connection $app, Ulid $tenant, callable $work): mixed
    {
        return $app->transactional(static function () use ($app, $tenant, $work): mixed {
            $app->executeStatement("SELECT set_config('app.tenant_id', ?, true)", [$tenant->toRfc4122()]);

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
     * Sets an environment variable of the kernel, or removes it for null.
     */
    private static function setting(string $name, ?string $value, ?string $env = null): void
    {
        $env ??= $value;
        if (null === $value) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $value;
        }
        if (null === $env) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
    }

    private static function url(string $variable): string
    {
        $url = $_SERVER[$variable] ?? null;

        return is_string($url) && '' !== $url ? $url : throw new RuntimeException($variable . ' is not set; run the tests through make test.');
    }

    private static function connect(string $url): Connection
    {
        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }
}
