<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\Record;

/**
 * A record of a dead-letter topic: the original record with the dlq- headers of
 * contracts/events/dead-letter.headers.schema.json.
 */
final readonly class DeadLetterRecord
{
    public const string HEADER_PREFIX = 'dlq-';

    public function __construct(
        public Record $record,
    ) {}

    /**
     * The topic of the original record, dlq-topic.
     */
    public function originTopic(): ?string
    {
        return $this->record->header('dlq-topic');
    }

    /**
     * The consumer group that dead-lettered the record, dlq-group.
     */
    public function group(): ?string
    {
        return $this->record->header('dlq-group');
    }

    public function reason(): ?DeadLetterReason
    {
        $reason = $this->record->header('dlq-reason');

        return null === $reason ? null : DeadLetterReason::tryFrom($reason);
    }

    /**
     * The first line of the message of the error, dlq-message, empty when there is none.
     */
    public function message(): string
    {
        return $this->record->header('dlq-message') ?? '';
    }

    /**
     * The headers of the original record, without the dlq- ones.
     *
     * @return array<string, string>
     */
    public function originalHeaders(): array
    {
        return array_filter($this->record->headers, static fn(string $name): bool => !str_starts_with($name, self::HEADER_PREFIX), ARRAY_FILTER_USE_KEY);
    }
}
