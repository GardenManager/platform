<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterFailed;
use GardenManager\Platform\Messaging\Consumer\DeadLetters;
use GardenManager\Platform\Messaging\Consumer\Record;

/**
 * Keeps the dead letters the broker confirms; the first $failures sends fail.
 */
final class RecordingDeadLetters implements DeadLetters
{
    /** @var list<array{record: Record, letter: DeadLetter}> */
    public array $sent = [];
    public int $failures = 0;
    public int $attempts = 0;
    public int $polls = 0;

    public function send(Record $record, DeadLetter $letter): void
    {
        ++$this->attempts;
        if ($this->failures > 0) {
            --$this->failures;

            throw new DeadLetterFailed('The broker did not confirm the dead letter.');
        }
        $this->sent[] = ['record' => $record, 'letter' => $letter];
    }

    public function poll(): void
    {
        ++$this->polls;
    }
}
