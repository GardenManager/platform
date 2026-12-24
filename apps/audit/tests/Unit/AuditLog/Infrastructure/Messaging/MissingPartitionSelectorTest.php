<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Infrastructure\Messaging;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionPolicy;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionRetention;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\MissingPartitionSelector;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterRecord;
use GardenManager\Platform\Messaging\DeadLetter\ReplayDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(MissingPartitionSelector::class)]
final class MissingPartitionSelectorTest extends TestCase
{
    public const string MISSING_PARTITION = 'An exception occurred while executing a query: SQLSTATE[23514]: Check violation: 7 ERROR:  no partition of relation "audit_entry" found for row';

    #[TestWith(['2026-12-16T09:59:59Z', ReplayDecision::Replay])]
    #[TestWith(['2026-06-01T02:00:00+02:00', ReplayDecision::Replay])]
    #[TestWith(['2026-07-31T23:59:59Z', ReplayDecision::Wait])]
    #[TestWith(['2027-02-28T23:59:59Z', ReplayDecision::Wait])]
    #[TestWith(['2027-03-01T00:00:00Z', ReplayDecision::Leave])]
    #[TestWith(['2026-06-01T01:59:59+02:00', ReplayDecision::Leave])]
    #[TestWith(['2025-01-15T00:00:00Z', ReplayDecision::Leave])]
    #[TestWith(['2001-01-01T00:00:00Z', ReplayDecision::Leave])]
    public function testAnEventDeadLetteredForAMissingPartitionIsReplayedOnceItsMonthHasOneWithinTheRetention(string $time, ReplayDecision $decision): void
    {
        self::assertSame($decision, self::selector()->select(self::letter(sprintf('{"time":"%s"}', $time))));
    }

    public function testAnEventOfTheCellIsDecidedByThePartitionsOfItsLog(): void
    {
        $missing = str_replace('"audit_entry"', '"cell_audit_entry"', self::MISSING_PARTITION);
        $december = PartitionMonth::of(new DateTimeImmutable('2026-12-01T00:00:00Z'));
        $letter = self::letter('{"time":"2026-12-16T09:59:59Z"}', message: $missing);
        $select = static fn(AuditPartitionsView $partitions): ReplayDecision => new MissingPartitionSelector(new PartitionPolicy(2, new PartitionRetention(12)), $partitions, new DateTimeImmutable('2026-12-16T10:00:00Z'), new NullLogger())->select($letter);

        self::assertSame(ReplayDecision::Replay, $select(new AuditPartitionsView([], [$december], false)));
        self::assertSame(ReplayDecision::Wait, $select(new AuditPartitionsView([$december], [], false)));
    }

    #[TestWith([DeadLetterReason::SchemaInvalid, self::MISSING_PARTITION])]
    #[TestWith([DeadLetterReason::Unprocessable, self::MISSING_PARTITION])]
    #[TestWith([DeadLetterReason::RetriesExhausted, 'An exception occurred while executing a query: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "audit_entry_source_event"'])]
    #[TestWith([DeadLetterReason::RetriesExhausted, 'An exception occurred while executing a query: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "audit_entry" violates check constraint "x"'])]
    #[TestWith([DeadLetterReason::RetriesExhausted, ''])]
    public function testEveryOtherDeadLetterIsLeft(DeadLetterReason $reason, string $message): void
    {
        self::assertSame(ReplayDecision::Leave, self::selector()->select(self::letter('{"time":"2026-12-16T09:00:00Z"}', $reason, $message)));
    }

    #[TestWith(['not json'])]
    #[TestWith(['{"type":"audit.data.changed.v1"}'])]
    #[TestWith(['{"time":"yesterday-ish"}'])]
    #[TestWith(['{"time":17}'])]
    public function testADeadLetterWithoutTheTimeOfItsEventIsLeft(string $value): void
    {
        self::assertSame(ReplayDecision::Leave, self::selector()->select(self::letter($value)));
    }

    private static function selector(): MissingPartitionSelector
    {
        $months = array_map(static fn(string $name): PartitionMonth => PartitionMonth::fromPartitionName(PartitionedLog::Tenants, $name) ?? self::fail($name), ['audit_entry_2025_01', 'audit_entry_2026_06', 'audit_entry_2026_12']);

        return new MissingPartitionSelector(new PartitionPolicy(2, new PartitionRetention(12)), new AuditPartitionsView($months, [], false), new DateTimeImmutable('2026-12-16T10:00:00Z'), new NullLogger());
    }

    private static function letter(string $value, DeadLetterReason $reason = DeadLetterReason::RetriesExhausted, string $message = self::MISSING_PARTITION): DeadLetterRecord
    {
        $original = new Record('audit.events.v1', 0, 7, 'key', $value);
        $letter = new DeadLetter($reason, \Doctrine\DBAL\Exception\DriverException::class, $message, 5, 'audit.entries', new DateTimeImmutable('2026-12-16T10:00:00Z'));

        return new DeadLetterRecord(new Record('audit.events.v1.dlq', 0, 3, $original->key, $original->value, $letter->headers($original)));
    }
}
