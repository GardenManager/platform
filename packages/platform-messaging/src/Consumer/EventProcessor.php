<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * Runs the handler of an event once per event: the inbox and the writes of the handler commit together.
 */
interface EventProcessor
{
    /**
     * @return bool false when the inbox already held the event, so the handler did not run
     */
    public function process(ConsumedEvent $event, EventHandler $handler): bool;
}
