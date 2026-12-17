<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

/**
 * The consumer whose dead letters the replay reads, and how long it waits for the broker.
 */
final readonly class ReplayOptions
{
    /**
     * @param string       $group   the group of the consumer; only its dead letters reach the selector
     * @param list<string> $topics  the topics of the consumer, whose dead-letter topics the replay reads
     * @param int          $timeout milliseconds the replay waits for the next dead letter or the end of a partition
     */
    public function __construct(
        public string $group,
        public array $topics,
        public int $timeout = 30000,
    ) {}
}
