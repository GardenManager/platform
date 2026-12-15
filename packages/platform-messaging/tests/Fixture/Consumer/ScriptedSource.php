<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use Closure;
use GardenManager\Platform\Messaging\Consumer\EventSource;
use GardenManager\Platform\Messaging\Consumer\Record;
use Symfony\Component\Clock\MockClock;

/**
 * The partitions of a group in memory: it delivers its records in order, nothing of a paused partition but those of
 * the partitions in $unpaused, and a wait for a record takes the time of the clock.
 */
final class ScriptedSource implements EventSource
{
    /** @var list<Record> */
    public array $records = [];
    /** @var list<string> the positions of the records it delivered */
    public array $delivered = [];
    /** @var list<string> the positions committed */
    public array $commits = [];
    /** @var array<int, true> the offsets whose commit the broker refuses */
    public array $refusedCommits = [];
    /** @var array<int, true> the partitions a pause does not reach */
    public array $unpaused = [];
    /** @var list<array{topic: string, partition: int, records: int}> */
    public array $lag = [];
    public int $pauses = 0;
    public int $resumes = 0;
    public int $receives = 0;
    public bool $opened = false;
    public bool $closed = false;
    public bool $paused = false;
    /** @var Closure(self): void|null runs at each receive */
    public ?Closure $onReceive = null;
    private int $generation = 0;

    public function __construct(private readonly MockClock $clock) {}

    public function add(Record ...$records): void
    {
        foreach ($records as $record) {
            $this->records[] = $record;
        }
    }

    /**
     * Takes the partitions away and assigns them again, from the record after the last commit of each.
     */
    public function rebalance(): void
    {
        ++$this->generation;
    }

    public function open(): void
    {
        $this->opened = true;
    }

    public function receive(int $milliseconds): ?Record
    {
        ++$this->receives;
        if (null !== $this->onReceive) {
            ($this->onReceive)($this);
        }
        foreach ($this->records as $index => $record) {
            if (!$this->paused || isset($this->unpaused[$record->partition])) {
                array_splice($this->records, $index, 1);
                $this->delivered[] = $record->position();

                return new Record($record->topic, $record->partition, $record->offset, $record->key, $record->value, $record->headers, $this->generation);
            }
        }
        $this->clock->sleep($milliseconds / 1000);

        return null;
    }

    public function owns(Record $record): bool
    {
        return !$this->closed && $record->generation === $this->generation;
    }

    public function commit(Record $record): bool
    {
        if (!$this->owns($record) || isset($this->refusedCommits[$record->offset])) {
            return false;
        }
        $this->commits[] = $record->position();

        return true;
    }

    public function pause(): void
    {
        ++$this->pauses;
        $this->paused = true;
    }

    public function resume(): void
    {
        ++$this->resumes;
        $this->paused = false;
    }

    public function lag(): array
    {
        return $this->lag;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
