<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateTimeImmutable;

/**
 * Why a record goes to the dead-letter topic of its topic: the dlq- headers next to its own.
 */
final readonly class DeadLetter
{
    public const int MESSAGE_BYTES = 1024;

    /**
     * @param string $error    the class of the exception, or the check that refused the record
     * @param int    $attempts how often the handler ran
     */
    public function __construct(
        public DeadLetterReason $reason,
        public string $error,
        public string $message,
        public int $attempts,
        public string $group,
        public DateTimeImmutable $time,
    ) {}

    /**
     * The headers of the dead letter of $record: its own, then those of contracts/events/dead-letter.headers.schema.json.
     * The message keeps its first line only: PostgreSQL puts the values of a row on the lines after it.
     *
     * @return array<string, string>
     */
    public function headers(Record $record): array
    {
        return [
            ...$record->headers,
            'dlq-topic' => $record->topic,
            'dlq-partition' => (string) $record->partition,
            'dlq-offset' => (string) $record->offset,
            'dlq-group' => $this->group,
            'dlq-reason' => $this->reason->value,
            'dlq-error' => $this->error,
            'dlq-message' => mb_strcut(explode("\n", $this->message, 2)[0], 0, self::MESSAGE_BYTES, 'UTF-8'),
            'dlq-attempts' => (string) $this->attempts,
            'dlq-time' => $this->time->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
