<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Console;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Audit\AuditLog\Infrastructure\Console\PartitionSettings;
use GardenManager\Audit\AuditLog\Infrastructure\Console\ReplayDeadLettersCommand;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\MissingPartitionSelector;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditEvents;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Testing\InMemoryDeadLetterTopics;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;

/**
 * The replay of the audit dead letters on the test database, with the dead-letter topics in memory: the audit events
 * dead-lettered for a month without a partition go back to their topic once the month has one, where the consumer
 * records each once, and every other dead letter stays. Each test starts from partitions of its own and restores those
 * of the other tests afterwards.
 */
#[CoversClass(ReplayDeadLettersCommand::class)]
#[CoversClass(MissingPartitionSelector::class)]
#[CoversClass(PartitionSettings::class)]
final class ReplayDeadLettersCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const array SETTINGS = ['AUDIT_PARTITIONS_AHEAD_MONTHS', 'AUDIT_RETENTION_MONTHS', 'DATABASE_URL'];

    private Connection $owner;
    /**
     * @var list<string>
     */
    private array $partitionsBefore;
    /**
     * @var array<string, array{server: mixed, env: mixed}>
     */
    private array $settingsBefore = [];
    private int $offset = 0;

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->settingsBefore[$name] = ['server' => $_SERVER[$name] ?? null, 'env' => $_ENV[$name] ?? null];
        }
        $this->owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(self::url('MIGRATIONS_DATABASE_URL')));
        $this->partitionsBefore = $this->partitions();
        self::setting('AUDIT_PARTITIONS_AHEAD_MONTHS', '3');
        self::setting('AUDIT_RETENTION_MONTHS', '12');
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        foreach ($this->settingsBefore as $name => ['server' => $server, 'env' => $env]) {
            self::setting($name, is_string($server) ? $server : null, is_string($env) ? $env : null);
        }
        $this->onlyPartitions(...$this->partitionsBefore);
        $this->owner->executeStatement('DELETE FROM audit_partition_change');
        $this->owner->close();
        parent::tearDown();
    }

    public function testTheEventsOfAMissingPartitionAreRecordedOnceTheirMonthHasOneAndEveryOtherDeadLetterStays(): void
    {
        self::mockTime('2100-06-15 12:00:00 UTC');
        $this->onlyPartitions('audit_entry_2099_05', 'audit_entry_2099_07', 'audit_entry_2100_06', 'audit_entry_2100_07');
        self::setting('DATABASE_URL', self::url('MIGRATIONS_DATABASE_URL'));
        self::bootKernel();
        $missing = $this->missingPartition();
        $events = [
            'this month' => AuditEvents::event(['time' => '2100-06-10T08:00:00Z']),
            'a gap since the oldest partition' => AuditEvents::event(['time' => '2100-01-10T08:00:00Z']),
            'a month ahead' => AuditEvents::event(['time' => '2100-08-10T08:00:00Z']),
            'past the retention, not yet dropped' => AuditEvents::event(['time' => '2099-05-20T08:00:00Z']),
            'past the retention, dropped' => AuditEvents::event(['time' => '2099-03-01T08:00:00Z']),
            'before the oldest partition' => AuditEvents::event(['time' => '2099-06-10T08:00:00Z']),
            'beyond the months ahead' => AuditEvents::event(['time' => '2101-01-01T08:00:00Z']),
        ];
        $topics = $this->topics();
        foreach (array_values($events) as $partition => $event) {
            $topics->deadLetter(self::original($event, $partition), self::letter(DeadLetterReason::RetriesExhausted, $missing));
        }
        $other = AuditEvents::event(['time' => '2100-06-10T08:00:00Z']);
        $topics->deadLetter(self::original($other, 7), self::letter(DeadLetterReason::Unprocessable, $missing));
        $topics->deadLetter(self::original($other, 8), self::letter(DeadLetterReason::RetriesExhausted, 'An exception occurred while executing a query: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "audit_entry_source_event"'));

        $first = $this->console('audit:dead-letters:replay');

        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getErrorOutput());
        self::assertSame("Replayed 1, left 6 and kept 2 waiting.\n", $first->getDisplay());
        self::assertSame([self::id($events['this month'])], $this->recordSent($topics));

        $maintained = $this->console('audit:partitions:maintain');
        self::assertSame(Command::SUCCESS, $maintained->getStatusCode(), $maintained->getErrorOutput());
        $second = $this->console('audit:dead-letters:replay');
        $third = $this->console('audit:dead-letters:replay');

        self::assertSame("Replayed 2, left 0 and kept 0 waiting.\n", $second->getDisplay());
        self::assertSame("Replayed 0, left 0 and kept 0 waiting.\n", $third->getDisplay());
        self::assertSame([self::id($events['a gap since the oldest partition']), self::id($events['a month ahead'])], $this->recordSent($topics));
        foreach ($events as $case => $event) {
            $recorded = in_array($case, ['this month', 'a gap since the oldest partition', 'a month ahead'], true);
            self::assertCount($recorded ? 1 : 0, AuditLogTables::entriesOf(Ulid::fromString(self::id($event))), $case);
        }
        self::assertCount(0, AuditLogTables::entriesOf(Ulid::fromString(self::id($other))));
        self::assertFalse($this->consume(AuditEvents::record($events['this month'])), 'the inbox absorbs an event sent back again');
        self::assertCount(1, AuditLogTables::entriesOf(Ulid::fromString(self::id($events['this month']))));
        $partitions = $this->partitions();
        foreach (['audit_entry_2099_03', 'audit_entry_2099_05', 'audit_entry_2099_06', 'audit_entry_2101_01'] as $none) {
            self::assertNotContains($none, $partitions);
        }
        self::assertSame(['audit_entry_2099_07', 'audit_entry_2099_08'], array_slice($partitions, 0, 2));
    }

    public function testTheAppRoleReadsThePartitionsAndSendsTheEventsBack(): void
    {
        self::mockTime('2100-06-15 12:00:00 UTC');
        $this->onlyPartitions('audit_entry_2100_06');
        self::bootKernel();
        $event = AuditEvents::event(['time' => '2100-06-10T08:00:00Z']);
        $this->topics()->deadLetter(self::original($event, 0), self::letter(DeadLetterReason::RetriesExhausted, $this->missingPartition()));

        $tester = $this->console('audit:dead-letters:replay');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertSame("Replayed 1, left 0 and kept 0 waiting.\n", $tester->getDisplay());
        self::assertSame([self::id($event)], $this->recordSent($this->topics()));
    }

    public function testAMissingSettingRefusesTheRunBeforeItReadsADeadLetter(): void
    {
        self::setting('AUDIT_RETENTION_MONTHS', null);
        self::bootKernel();
        $topics = $this->topics();
        $topics->deadLetter(self::original(AuditEvents::event(), 0), self::letter(DeadLetterReason::RetriesExhausted, $this->missingPartition()));

        $tester = $this->console('audit:dead-letters:replay');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("Set AUDIT_RETENTION_MONTHS.\n", $tester->getErrorOutput());
        self::assertSame(['The replay of the audit dead letters refused to run: Set AUDIT_RETENTION_MONTHS.'], CapturedLog::messages('error'));
        self::assertSame([], $topics->committed);
        self::assertSame([], $topics->sent);
    }

    public function testARecordTheBrokerDoesNotConfirmFailsTheRunAndStaysUncommitted(): void
    {
        self::mockTime('2100-06-15 12:00:00 UTC');
        $this->onlyPartitions('audit_entry_2100_06');
        self::bootKernel();
        $topics = $this->topics();
        $topics->deadLetter(self::original(AuditEvents::event(['time' => '2100-06-10T08:00:00Z']), 0), self::letter(DeadLetterReason::RetriesExhausted, $this->missingPartition()));
        $topics->failures = 1;

        $failed = $this->console('audit:dead-letters:replay');

        self::assertSame(Command::FAILURE, $failed->getStatusCode());
        self::assertSame("The broker did not confirm the record for audit.events.v1.\n", $failed->getErrorOutput());
        self::assertSame(['The replay of the audit dead letters failed; its next run goes on from the last record it committed: The broker did not confirm the record for audit.events.v1.'], CapturedLog::messages('error'));
        self::assertSame([], $topics->committed);
        self::assertSame("Replayed 1, left 0 and kept 0 waiting.\n", $this->console('audit:dead-letters:replay')->getDisplay());
    }

    /**
     * The first line of the message with which the audit log refuses an entry of a month without a partition.
     */
    private function missingPartition(): string
    {
        try {
            $this->consume(AuditEvents::record(AuditEvents::event(['time' => '2001-01-01T00:00:00Z'])));
        } catch (DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());

            return $exception->getMessage();
        }

        self::fail('The audit log took an entry of a month without a partition.');
    }

    /**
     * Records the events sent back since the last call through the consumer runtime of the audit service.
     *
     * @return list<string> their event ids
     */
    private function recordSent(InMemoryDeadLetterTopics $topics): array
    {
        $ids = [];
        foreach (array_slice($topics->sent, $this->offset) as $sent) {
            self::assertSame(AuditEvents::TOPIC, $sent['topic']);
            self::assertTrue($this->consume(new Record($sent['topic'], 0, $this->offset++, $sent['key'], $sent['value'], $sent['headers'])));
            $event = json_decode((string) $sent['value'], true, flags: JSON_THROW_ON_ERROR);
            $ids[] = is_array($event) && is_string($event['id'] ?? null) ? $event['id'] : self::fail('An event without an id was sent back.');
        }

        return $ids;
    }

    private function consume(Record $record): bool
    {
        $consumed = self::service(EventDecoder::class)->decode($record);
        self::assertInstanceOf(ConsumedEvent::class, $consumed);
        $handler = self::service(EventHandlers::class)->for($consumed->type);
        self::assertInstanceOf(EventHandler::class, $handler);

        return self::service(EventProcessor::class)->process($consumed, $handler);
    }

    private function console(string $command): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find($command));
        $tester->execute([], ['capture_stderr_separately' => true]);

        return $tester;
    }

    private function topics(): InMemoryDeadLetterTopics
    {
        return self::service(InMemoryDeadLetterTopics::class);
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
     * @param array<string, mixed> $event
     */
    private static function original(array $event, int $partition): Record
    {
        $record = AuditEvents::record($event);

        return new Record($record->topic, $partition, 0, $record->key, $record->value, $record->headers);
    }

    private static function letter(DeadLetterReason $reason, string $message): DeadLetter
    {
        return new DeadLetter($reason, DriverException::class, $message, 5, 'audit.entries', new DateTimeImmutable('2100-06-01T00:00:00Z'));
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function id(array $event): string
    {
        return is_string($event['id'] ?? null) ? $event['id'] : throw new RuntimeException('The event has no id.');
    }

    /**
     * Leaves exactly the partitions named, creating those that are missing.
     */
    private function onlyPartitions(string ...$names): void
    {
        foreach (array_diff($this->partitions(), $names) as $name) {
            $this->owner->executeStatement('DROP TABLE ' . $this->owner->quoteSingleIdentifier($name));
        }
        foreach (array_diff($names, $this->partitions()) as $name) {
            $this->owner->fetchOne('SELECT audit_entry_create_partition(?)', [substr($name, strlen('audit_entry_'), 4) . '-' . substr($name, -2) . '-01']);
        }
    }

    /**
     * @return list<string>
     */
    private function partitions(): array
    {
        return array_map(
            static fn(mixed $name): string => is_string($name) ? $name : throw new RuntimeException('Expected a partition.'),
            $this->owner->fetchFirstColumn("SELECT inhrelid::regclass::text FROM pg_inherits WHERE inhparent = 'audit_entry'::regclass ORDER BY 1"),
        );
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
