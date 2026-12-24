<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Messaging;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditPartitionsQuery;
use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Infrastructure\Console\PartitionSettings;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\MissingPartitionSelector;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\PermissionChangedHandler;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterRecord;
use GardenManager\Platform\Messaging\DeadLetter\ReplayDecision;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;

/**
 * The rule of the replay of the audit dead letters on the test database, as the app role reads the partitions and as
 * the consumer refuses an entry of a month without one: an event dead-lettered for a missing partition is replayed once
 * its month has a partition within the retention, which the partition job creates for a gap and a month ahead, and its
 * event, sent back as it was, is recorded once; every other dead letter stays. The replay against a real broker is
 * make test-audit-consumer. Each test starts from partitions of its own and restores those of the other tests
 * afterwards.
 */
#[CoversClass(MissingPartitionSelector::class)]
#[CoversClass(PartitionSettings::class)]
final class MissingPartitionDeadLettersTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const array SETTINGS = ['AUDIT_PARTITIONS_AHEAD_MONTHS', 'AUDIT_RETENTION_MONTHS', 'DATABASE_URL'];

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
        $this->owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(self::url('MIGRATIONS_DATABASE_URL')));
        $this->partitionsBefore = AuditLogTables::partitions();
        $this->cellPartitionsBefore = AuditLogTables::partitions(PartitionedLog::Cell);
        self::setting('AUDIT_PARTITIONS_AHEAD_MONTHS', '3');
        self::setting('AUDIT_RETENTION_MONTHS', '12');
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

    public function testTheEventsOfAMissingPartitionAreReplayedOnceTheirMonthHasOneAndEveryOtherDeadLetterStays(): void
    {
        self::mockTime('2100-06-15 12:00:00 UTC');
        AuditLogTables::onlyPartitions(PartitionedLog::Tenants, 'audit_entry_2099_05', 'audit_entry_2099_07', 'audit_entry_2100_06', 'audit_entry_2100_07');
        self::bootKernel();
        $missing = $this->missingPartition(AuditEvents::event(['time' => '2001-01-01T00:00:00Z']));
        $events = [
            'this month' => AuditEvents::event(['time' => '2100-06-10T08:00:00Z']),
            'a gap since the oldest partition' => AuditEvents::event(['time' => '2100-01-10T08:00:00Z']),
            'a month ahead' => AuditEvents::event(['time' => '2100-08-10T08:00:00Z']),
            'past the retention, not yet dropped' => AuditEvents::event(['time' => '2099-05-20T08:00:00Z']),
            'past the retention, dropped' => AuditEvents::event(['time' => '2099-03-01T08:00:00Z']),
            'before the oldest partition' => AuditEvents::event(['time' => '2099-06-10T08:00:00Z']),
            'beyond the months ahead' => AuditEvents::event(['time' => '2101-01-01T08:00:00Z']),
        ];
        $other = AuditEvents::event(['time' => '2100-06-10T08:00:00Z']);
        $letters = [];
        foreach ($events as $case => $event) {
            $letters[$case] = self::letter($event, DeadLetterReason::RetriesExhausted, $missing);
        }
        $letters['another reason'] = self::letter($other, DeadLetterReason::Unprocessable, $missing);
        $letters['another error'] = self::letter($other, DeadLetterReason::RetriesExhausted, 'An exception occurred while executing a query: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "audit_entry_source_event"');

        self::assertSame([
            'this month' => ReplayDecision::Replay,
            'a gap since the oldest partition' => ReplayDecision::Wait,
            'a month ahead' => ReplayDecision::Wait,
            'past the retention, not yet dropped' => ReplayDecision::Leave,
            'past the retention, dropped' => ReplayDecision::Leave,
            'before the oldest partition' => ReplayDecision::Leave,
            'beyond the months ahead' => ReplayDecision::Leave,
            'another reason' => ReplayDecision::Leave,
            'another error' => ReplayDecision::Leave,
        ], $this->decide($letters));
        self::assertSame(ProcessOutcome::Handled, $this->consume(AuditEvents::record($events['this month'])));

        $maintained = new CommandTester($this->ownerApplication()->find('audit:partitions:maintain'));
        $maintained->execute([], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $maintained->getStatusCode(), $maintained->getErrorOutput());
        self::ensureKernelShutdown();
        self::setting('DATABASE_URL', self::before($this->settingsBefore['DATABASE_URL']['server'] ?? null), self::before($this->settingsBefore['DATABASE_URL']['env'] ?? null));
        self::bootKernel();

        self::assertSame([
            'this month' => ReplayDecision::Replay,
            'a gap since the oldest partition' => ReplayDecision::Replay,
            'a month ahead' => ReplayDecision::Replay,
            'past the retention, not yet dropped' => ReplayDecision::Leave,
            'past the retention, dropped' => ReplayDecision::Leave,
            'before the oldest partition' => ReplayDecision::Leave,
            'beyond the months ahead' => ReplayDecision::Leave,
            'another reason' => ReplayDecision::Leave,
            'another error' => ReplayDecision::Leave,
        ], $this->decide($letters));
        self::assertSame(ProcessOutcome::Handled, $this->consume(AuditEvents::record($events['a gap since the oldest partition'])));
        self::assertSame(ProcessOutcome::Handled, $this->consume(AuditEvents::record($events['a month ahead'])));
        self::assertSame(ProcessOutcome::HeldByInbox, $this->consume(AuditEvents::record($events['this month'])), 'the inbox absorbs an event sent back again');
        foreach (['this month', 'a gap since the oldest partition', 'a month ahead'] as $case) {
            self::assertCount(1, AuditLogTables::entriesOf(Ulid::fromString(self::id($events[$case]))), $case);
        }
        $partitions = AuditLogTables::partitions();
        foreach (['audit_entry_2099_03', 'audit_entry_2099_05', 'audit_entry_2099_06', 'audit_entry_2101_01'] as $none) {
            self::assertNotContains($none, $partitions);
        }
        self::assertSame(['audit_entry_2099_07', 'audit_entry_2099_08'], array_slice($partitions, 0, 2));
    }

    public function testAnEventOfTheCellWaitsForThePartitionOfItsOwnLog(): void
    {
        self::mockTime('2100-06-15 12:00:00 UTC');
        AuditLogTables::onlyPartitions(PartitionedLog::Tenants, 'audit_entry_2100_06');
        AuditLogTables::onlyPartitions(PartitionedLog::Cell);
        self::bootKernel();
        $event = [...AuditEvents::example(PermissionChangedHandler::CELL_TYPE), 'id' => new Ulid()->toBase32(), 'time' => '2100-06-10T08:00:00Z'];
        $letters = ['this month' => self::letter($event, DeadLetterReason::RetriesExhausted, $this->missingPartition($event))];

        self::assertSame(['this month' => ReplayDecision::Wait], $this->decide($letters));
        AuditLogTables::onlyPartitions(PartitionedLog::Cell, 'cell_audit_entry_2100_06');
        self::assertSame(['this month' => ReplayDecision::Replay], $this->decide($letters));
        self::assertSame(ProcessOutcome::Handled, $this->consume(AuditEvents::record($event)));
    }

    public function testTheReplayRefusesToRunWithoutTheSettingsOfThePartitions(): void
    {
        foreach ([['AUDIT_RETENTION_MONTHS', 'Set AUDIT_RETENTION_MONTHS.'], ['AUDIT_PARTITIONS_AHEAD_MONTHS', 'Set AUDIT_PARTITIONS_AHEAD_MONTHS.']] as [$setting, $refusal]) {
            self::ensureKernelShutdown();
            self::setting('AUDIT_PARTITIONS_AHEAD_MONTHS', '3');
            self::setting('AUDIT_RETENTION_MONTHS', '12');
            self::setting($setting, null);
            $tester = new CommandTester(new Application(self::bootKernel())->find('audit:dead-letters:replay'));

            $tester->execute([], ['capture_stderr_separately' => true]);

            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            self::assertSame('', $tester->getDisplay());
            self::assertSame($refusal . "\n", $tester->getErrorOutput());
        }
    }

    /**
     * The decision of the replay for each dead letter, with the partitions as the app role reads them now.
     *
     * @param array<string, DeadLetterRecord> $letters
     *
     * @return array<string, ReplayDecision>
     */
    private function decide(array $letters): array
    {
        $queries = self::service(QueryBus::class);
        $view = self::service(TenantTransaction::class)->run(static fn(): AuditPartitionsView => $queries->ask(new ListAuditPartitionsQuery(Principal::service('audit'))), readOnly: true);
        $selector = new MissingPartitionSelector(self::service(PartitionSettings::class)->policy(), $view, self::service(ClockInterface::class)->now(), new NullLogger());

        return array_map($selector->select(...), $letters);
    }

    /**
     * The message with which the audit log refuses the entry of the event, of a month without a partition.
     *
     * @param array<string, mixed> $event
     */
    private function missingPartition(array $event): string
    {
        try {
            $this->consume(AuditEvents::record($event));
        } catch (DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());

            return $exception->getMessage();
        }

        self::fail('The audit log took an entry of a month without a partition.');
    }

    private function consume(Record $record): ProcessOutcome
    {
        $consumed = self::service(EventDecoder::class)->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $consumed);
        $handler = self::service(EventHandlers::class)->for($consumed->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return self::service(EventProcessor::class)->process($consumed, $handler);
    }

    /**
     * A kernel whose connection is the owner role, as the partition job needs.
     */
    private function ownerApplication(): Application
    {
        self::ensureKernelShutdown();
        self::setting('DATABASE_URL', self::url('MIGRATIONS_DATABASE_URL'));

        return new Application(self::bootKernel());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * The dead letter of an audit event, as audit-consumer writes it.
     *
     * @param array<string, mixed> $event
     */
    private static function letter(array $event, DeadLetterReason $reason, string $message): DeadLetterRecord
    {
        $original = AuditEvents::record($event);
        $letter = new DeadLetter($reason, DriverException::class, $message, 5, 'audit.entries', new DateTimeImmutable('2100-06-01T00:00:00Z'));

        return new DeadLetterRecord(new Record($original->topic . '.dlq', 0, 0, $original->key, $original->value, $letter->headers($original)));
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function id(array $event): string
    {
        return is_string($event['id'] ?? null) ? $event['id'] : throw new RuntimeException('The event has no id.');
    }

    private static function before(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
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
}
