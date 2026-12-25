<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use RuntimeException;

/**
 * A step failed for a reason that another attempt may well meet again; Steps gives it a few attempts.
 */
final class StepFailed extends RuntimeException
{
    /**
     * @param class-string $cause
     */
    public function __construct(string $step, string $cause)
    {
        parent::__construct(sprintf('%s failed with %s.', $step, $cause));
    }
}
