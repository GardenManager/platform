<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use RuntimeException;

/**
 * A step could not reach what it needs, such as its database; Temporal tries it again for as long as it takes.
 */
final class StepUnavailable extends RuntimeException
{
    /**
     * @param class-string $cause
     */
    public function __construct(string $step, string $cause)
    {
        parent::__construct(sprintf('%s could not reach what it needs: %s.', $step, $cause));
    }
}
