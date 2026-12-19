<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\DeadLetter;

use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterStream;
use GardenManager\Platform\Messaging\DeadLetter\ReplayFailed;
use GardenManager\Platform\Messaging\DeadLetter\ReplayPublisher;
use GardenManager\Platform\Messaging\Outbox\EventTopics;

/**
 * Dead-letter topics in memory for the unit tests of the replay: the dead letters of each partition in order, the offsets the
 * replay's group committed and the records it sent back. The first $failures sends fail, and open() fails with
 * $openFailure when it is set.
 */
final class InMemoryDeadLetterTopics implements DeadLetterStream, ReplayPublisher
{
    /** @var array<string, array<int, int>> the offset after the last commit, by topic and partition */
    public array $committed = [];
    /** @var list<array{topic: string, key: ?string, value: ?string, headers: array<string, string>}> */
    public array $sent = [];
    public int $failures = 0;
    public ?string $openFailure = null;
    public int $closes = 0;
    public int $polls = 0;
    /** @var array<string, array<int, list<Record>>> by topic and partition */
    private array $records = [];
    /** @var list<Record> what the open run still reads */
    private array $reading = [];

    /**
     * Appends the dead letter of $original to the dead-letter topic of its topic, in the partition of the original.
     */
    public function deadLetter(Record $original, DeadLetter $letter): Record
    {
        $topic = $original->topic . EventTopics::DEAD_LETTERS;
        $offset = count($this->records[$topic][$original->partition] ?? []);

        return $this->records[$topic][$original->partition][] = new Record($topic, $original->partition, $offset, $original->key, $original->value, $letter->headers($original));
    }

    /**
     * Appends records to their topics as they are, such as a record of a dead-letter topic without its dlq- headers.
     */
    public function add(Record ...$records): void
    {
        foreach ($records as $record) {
            $this->records[$record->topic][$record->partition][] = $record;
        }
    }

    public function open(array $topics): void
    {
        if (null !== $this->openFailure) {
            throw new ReplayFailed($this->openFailure);
        }
        $this->reading = [];
        foreach ($topics as $topic) {
            foreach ($this->records[$topic] ?? [] as $partition => $records) {
                foreach ($records as $record) {
                    if ($record->offset >= ($this->committed[$topic][$partition] ?? 0)) {
                        $this->reading[] = $record;
                    }
                }
            }
        }
    }

    public function next(int $milliseconds): ?Record
    {
        return array_shift($this->reading);
    }

    public function commit(Record $record): void
    {
        $this->committed[$record->topic][$record->partition] = $record->offset + 1;
    }

    public function hold(Record $record): void
    {
        $this->reading = array_values(array_filter($this->reading, static fn(Record $other): bool => $other->topic !== $record->topic || $other->partition !== $record->partition));
    }

    public function close(): void
    {
        ++$this->closes;
        $this->reading = [];
    }

    public function poll(): void
    {
        ++$this->polls;
    }

    public function send(string $topic, ?string $key, ?string $value, array $headers): void
    {
        if ($this->failures > 0) {
            --$this->failures;

            throw new ReplayFailed(sprintf('The broker did not confirm the record for %s.', $topic));
        }
        $this->sent[] = ['topic' => $topic, 'key' => $key, 'value' => $value, 'headers' => $headers];
    }
}
