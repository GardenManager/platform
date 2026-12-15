<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use InvalidArgumentException;

/**
 * The retries of a consumer and its timing, in milliseconds, and the retention of its inbox.
 */
final readonly class ConsumerOptions
{
    /**
     * @param string $group           the consumer group, which the dead letters name
     * @param int    $attempts        how often a handler that fails runs before the record is dead-lettered
     * @param int    $backoff         the pause after the first failed attempt, doubled after each further one
     * @param int    $maxBackoff      the longest pause between two attempts
     * @param int    $pollTimeout     how long one poll waits for a record
     * @param int    $metricsInterval how often the consumer exports its metrics
     * @param int    $inboxRetention  how many days the inbox keeps a processed event
     * @param int    $pruneInterval   the pause between two prunings of the inbox
     * @param int    $pruneBatch      the inbox rows deleted at once, between two polls
     */
    public function __construct(
        public string $group = 'consumer',
        public int $attempts = 5,
        public int $backoff = 1000,
        public int $maxBackoff = 30000,
        public int $pollTimeout = 500,
        public int $metricsInterval = 5000,
        public int $inboxRetention = 30,
        public int $pruneInterval = 3600000,
        public int $pruneBatch = 1000,
    ) {
        $options = [$attempts, $backoff, $maxBackoff, $pollTimeout, $metricsInterval, $inboxRetention, $pruneInterval, $pruneBatch];
        if (min($options) < 1 || '' === $group) {
            throw new InvalidArgumentException('Every option of the consumer must be positive, and the group must have a name.');
        }
    }
}
