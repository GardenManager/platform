<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use InvalidArgumentException;

/**
 * The timing of a starter, in milliseconds, and the size of its batches.
 */
final readonly class StarterOptions
{
    /**
     * @param int $pollInterval    the pause after a poll that found nothing due
     * @param int $lockInterval    the pause between two attempts of a follower to take the lock
     * @param int $retryDelay      the pause after a failure of the database or of Temporal
     * @param int $backoff         the wait of a start after its first refusal, doubled after each further one
     * @param int $maxBackoff      the longest wait of a refused start
     * @param int $metricsInterval how often the starter checks its lock and exports its metrics
     */
    public function __construct(
        public int $batchSize = 100,
        public int $pollInterval = 250,
        public int $lockInterval = 1000,
        public int $retryDelay = 1000,
        public int $backoff = 1000,
        public int $maxBackoff = 60000,
        public int $metricsInterval = 5000,
    ) {
        if (min($batchSize, $pollInterval, $lockInterval, $retryDelay, $backoff, $maxBackoff, $metricsInterval) < 1) {
            throw new InvalidArgumentException('Every option of the starter must be positive.');
        }
    }

    /**
     * How long a start waits that was refused $refusals times.
     */
    public function backoffAfter(int $refusals): int
    {
        return min($this->maxBackoff, $this->backoff * 2 ** clamp($refusals - 1, 0, 20));
    }
}
