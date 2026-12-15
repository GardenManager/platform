<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use InvalidArgumentException;

/**
 * The timing of a relay, in milliseconds, and the size of its batches.
 */
final readonly class RelayOptions
{
    /**
     * @param int $pollInterval the pause after a poll that found the outbox empty
     * @param int $lockInterval the pause between two attempts of a follower to take the lock
     * @param int $waitStep how long one wait for delivery reports lasts before the relay checks its lock and metrics
     * @param int $shutdownTimeout how long a stopping relay waits for outstanding reports before it abandons them
     * @param int $retryDelay the pause after a failed delivery or a failure of the database
     * @param int $metricsInterval how often the relay checks its lock and exports its metrics
     */
    public function __construct(
        public int $batchSize = 500,
        public int $pollInterval = 250,
        public int $lockInterval = 1000,
        public int $waitStep = 500,
        public int $shutdownTimeout = 10000,
        public int $retryDelay = 1000,
        public int $metricsInterval = 5000,
    ) {
        $options = [$batchSize, $pollInterval, $lockInterval, $waitStep, $shutdownTimeout, $retryDelay, $metricsInterval];
        if (min($options) < 1) {
            throw new InvalidArgumentException('Every option of the relay must be positive.');
        }
    }
}
