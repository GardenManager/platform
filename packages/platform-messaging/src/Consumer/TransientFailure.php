<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Throwable;

/**
 * A failure of a handler that says nothing about its event, such as an unavailable dependency: the consumer retries
 * the event for as long as it takes and never dead-letters it.
 */
interface TransientFailure extends Throwable {}
