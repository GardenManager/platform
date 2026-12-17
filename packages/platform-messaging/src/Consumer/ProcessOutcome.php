<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * What processing an event came to; each commits its record.
 */
enum ProcessOutcome
{
    /** The handler ran, and its writes commit with the inbox claim. */
    case Handled;
    /** The inbox already held the event, so the handler did not run. */
    case HeldByInbox;
    /** The handler found the event processed before and threw EventAlreadyProcessed; the inbox claim commits. */
    case AlreadyProcessed;
}
