<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use RuntimeException;

/**
 * The broker did not deliver the dead letters, confirm a record sent back or take an offset in time; the replay stops
 * without committing past the record in process.
 */
final class ReplayFailed extends RuntimeException {}
