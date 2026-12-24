<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\BestEffort;

use GardenManager\Platform\Messaging\Outbox\EncodedEvent;

/**
 * Sends an event to its topic without the outbox, for one that may be lost.
 */
interface BestEffortPublisher
{
    /**
     * @return bool whether the broker confirmed the event in time; false for one that is given up, which may have
     *              reached the topic all the same
     */
    public function publish(EncodedEvent $event): bool;
}
