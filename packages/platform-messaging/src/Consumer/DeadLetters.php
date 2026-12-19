<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * The dead-letter topics, <topic>.dlq for each topic.
 */
interface DeadLetters
{
    /**
     * Sends the record unchanged, with the headers of the dead letter, to the dead-letter topic of its topic, and
     * returns once the broker confirmed it.
     *
     * @throws DeadLetterFailed when the broker did not confirm it
     */
    public function send(Record $record, DeadLetter $letter): void;

    /**
     * Serves the log lines and errors of the producer between two dead letters.
     */
    public function poll(): void;
}
