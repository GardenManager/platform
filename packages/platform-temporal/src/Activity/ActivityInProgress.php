<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use RuntimeException;
use Throwable;

/**
 * An earlier attempt of the activity, which Temporal gave up, is still at work.
 */
final class ActivityInProgress extends RuntimeException implements TransientFailure
{
    public static function of(string $step, Throwable $previous): self
    {
        return new self(sprintf('An earlier attempt of %s is still at work.', $step), previous: $previous);
    }
}
