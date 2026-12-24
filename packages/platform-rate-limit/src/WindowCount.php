<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

/**
 * How many tokens a window holds, those over its limit included, and when it ends.
 */
final readonly class WindowCount
{
    public function __construct(
        public int $count,
        public int $limit,
        /** Whole seconds, at least 1. */
        public int $secondsLeft,
    ) {}

    public function exceeded(): bool
    {
        return $this->count > $this->limit;
    }

    /**
     * Whether this is the token that exceeded the limit first.
     */
    public function exceededNow(): bool
    {
        return $this->count === $this->limit + 1;
    }
}
