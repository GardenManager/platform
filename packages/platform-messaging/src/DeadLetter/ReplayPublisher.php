<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

/**
 * Sends a record back to its topic and waits until the broker confirms it.
 */
interface ReplayPublisher
{
    /**
     * @param array<string, string> $headers
     *
     * @throws ReplayFailed when the broker did not confirm it
     */
    public function send(string $topic, ?string $key, ?string $value, array $headers): void;

    /**
     * Serves the log lines and errors of the producer between two records.
     */
    public function poll(): void;
}
