<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * Handles the events of one type, which #[AsEventHandler] names. It runs inside the tenant transaction of the tenant
 * of the event, or outside every tenant for a fact of the cell, on the tenant connection, in which the inbox records
 * the event; it may run again after a failure.
 */
interface EventHandler
{
    /**
     * @throws UnprocessableEvent    to dead-letter the event at once
     * @throws TransientFailure      to retry it for as long as it takes
     * @throws EventAlreadyProcessed to commit it as a duplicate when what it does is already done
     */
    public function handle(ConsumedEvent $event): void;
}
