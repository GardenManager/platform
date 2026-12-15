<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use RuntimeException;

/**
 * A handler refuses an event that no retry can process: the consumer dead-letters it at once.
 */
final class UnprocessableEvent extends RuntimeException {}
