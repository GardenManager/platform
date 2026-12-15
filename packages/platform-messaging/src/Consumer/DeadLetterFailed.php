<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use RuntimeException;

/**
 * The broker did not confirm a dead letter.
 */
final class DeadLetterFailed extends RuntimeException {}
