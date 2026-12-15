<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use RuntimeException;

/**
 * The producer refused an event before sending it.
 */
final class PublishFailed extends RuntimeException {}
