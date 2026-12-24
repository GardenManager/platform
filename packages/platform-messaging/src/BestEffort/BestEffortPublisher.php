<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\BestEffort;

use GardenManager\Platform\Messaging\Outbox\EncodedEvent;
use GardenManager\Platform\Messaging\Relay\PublishFailed;

/**
 * Sends an event to its topic without the outbox, for one that may be lost.
 */
interface BestEffortPublisher
{
    /**
     * @return bool whether the broker confirmed the event in time; false for one that is given up, which may have
     *              reached the topic all the same
     *
     * @throws PublishFailed when the producer refuses the event, such as after a fatal error or for a setting it does not know
     */
    public function publish(EncodedEvent $event): bool;
}
