<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use DateTimeImmutable;
use Exception;
use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Audit\AuditLog\Domain\Enum\Admission;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionPolicy;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterRecord;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterSelector;
use GardenManager\Platform\Messaging\DeadLetter\ReplayDecision;
use Psr\Log\LoggerInterface;

/**
 * Picks the audit events that were dead-lettered because their audit log had no partition for their month: it replays
 * one whose month has a partition within the retention now, waits with one whose partition the partition job creates
 * on its next run, and leaves one whose month is past the retention, before the oldest partition or beyond the months
 * ahead, as it leaves every other dead letter.
 */
final readonly class MissingPartitionSelector implements DeadLetterSelector
{
    public const string SQLSTATE = 'SQLSTATE[23514]';
    public const string NO_PARTITION = '/no partition of relation "(audit_entry|cell_audit_entry)" found for row/';

    /**
     * @param AuditPartitionsView $partitions the months that have a partition of each log
     */
    public function __construct(
        private PartitionPolicy $policy,
        private AuditPartitionsView $partitions,
        private DateTimeImmutable $now,
        private LoggerInterface $logger,
    ) {}

    public function select(DeadLetterRecord $letter): ReplayDecision
    {
        $message = $letter->message();
        if (DeadLetterReason::RetriesExhausted !== $letter->reason() || !str_contains($message, self::SQLSTATE) || 1 !== preg_match(self::NO_PARTITION, $message, $relation)) {
            return ReplayDecision::Leave;
        }
        $time = self::time($letter->record->value);
        if (null === $time) {
            return ReplayDecision::Leave;
        }
        $log = PartitionedLog::from($relation[1]);
        $month = PartitionMonth::of($time);
        $admission = $this->policy->admits($month, $this->partitions->months($log), $this->now);
        $context = ['position' => $letter->record->position(), 'partition' => $month->partitionName($log)];
        if (Admission::Later === $admission) {
            $this->logger->warning('The audit event dead-lettered at {position} waits for the partition {partition}, which the partition job creates.', $context);
        } elseif (Admission::Never === $admission) {
            $this->logger->notice('The audit event dead-lettered at {position} stays in the dead-letter topic: its month {partition} is past the retention, before the oldest partition or beyond the months ahead.', $context);
        }

        return match ($admission) {
            Admission::Now => ReplayDecision::Replay,
            Admission::Later => ReplayDecision::Wait,
            Admission::Never => ReplayDecision::Leave,
        };
    }

    /**
     * The time of the audit event, which the consumer decoded before its handler failed.
     */
    private static function time(?string $value): ?DateTimeImmutable
    {
        $event = null === $value ? null : json_decode($value, true);
        $time = is_array($event) ? $event['time'] ?? null : null;
        if (!is_string($time)) {
            return null;
        }
        try {
            return new DateTimeImmutable($time);
        } catch (Exception) {
            return null;
        }
    }
}
