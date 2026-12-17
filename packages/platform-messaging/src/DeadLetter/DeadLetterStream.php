<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use GardenManager\Platform\Messaging\Consumer\Record;

/**
 * The dead-letter topics as one run of the replay reads them: from the committed offsets of its group up to the end
 * each partition had when the run opened them.
 */
interface DeadLetterStream
{
    /**
     * @param list<string> $topics the dead-letter topics
     *
     * @throws ReplayFailed when the broker does not answer in time
     */
    public function open(array $topics): void;

    /**
     * The next record before the end of its partition, or null once every partition reached its end or is held.
     *
     * @throws ReplayFailed when neither a record nor the end of a partition came within $milliseconds
     */
    public function next(int $milliseconds): ?Record;

    /**
     * Commits the offset after the record for the group of the replay.
     *
     * @throws ReplayFailed
     */
    public function commit(Record $record): void;

    /**
     * Stops reading the partition of the record, whose committed offset stays before it.
     */
    public function hold(Record $record): void;

    public function close(): void;
}
