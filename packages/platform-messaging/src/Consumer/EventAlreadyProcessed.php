<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use RuntimeException;

/**
 * A handler finds what its event does already done, as when the event comes again after the inbox forgot it: the
 * consumer commits the inbox claim of the event and counts it as a duplicate. What the handler wrote before commits
 * with the claim, so it throws this before it writes, or after a savepoint undid its writes.
 */
final class EventAlreadyProcessed extends RuntimeException {}
