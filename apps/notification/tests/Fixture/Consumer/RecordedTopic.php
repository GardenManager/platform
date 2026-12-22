<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Fixture\Consumer;

use Closure;
use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetters;
use GardenManager\Platform\Messaging\Consumer\EventSource;
use GardenManager\Platform\Messaging\Consumer\Record;

/**
 * A topic with these records and its dead-letter topic; it calls $end once every record was received.
 */
#[WorkerState(reason: 'A test creates one for each run of a consumer.')]
final class RecordedTopic implements EventSource, DeadLetters
{
    public ?Closure $end = null;
    /** @var list<int> */
    public array $committed = [];
    /** @var list<array{record: Record, headers: array<string, string>}> */
    public array $deadLetters = [];

    /**
     * @param list<Record> $records
     */
    public function __construct(
        private array $records,
    ) {}

    public function open(): void {}

    public function receive(int $milliseconds): ?Record
    {
        $record = array_shift($this->records);
        if (null === $record && null !== $this->end) {
            ($this->end)();
        }

        return $record;
    }

    public function owns(Record $record): bool
    {
        return true;
    }

    public function commit(Record $record): bool
    {
        $this->committed[] = $record->offset;

        return true;
    }

    public function pause(): void {}

    public function resume(): void {}

    public function lag(): array
    {
        return [];
    }

    public function close(): void {}

    public function send(Record $record, DeadLetter $letter): void
    {
        $this->deadLetters[] = ['record' => $record, 'headers' => $letter->headers($record)];
    }

    public function poll(): void {}

    /**
     * The header of each dead letter.
     *
     * @return list<string|null>
     */
    public function deadLetterHeaders(string $name): array
    {
        return array_map(static fn(array $letter): ?string => $letter['headers'][$name] ?? null, $this->deadLetters);
    }
}
