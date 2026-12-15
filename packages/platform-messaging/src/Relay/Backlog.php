<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use DateTimeImmutable;

/**
 * The unpublished events of the outbox: how many there are and when the oldest of them was written.
 */
final readonly class Backlog
{
    public function __construct(
        public int $count,
        public ?DateTimeImmutable $oldest,
    ) {}

    /**
     * The age of the oldest unpublished event in seconds, 0 when there is none.
     */
    public function lag(DateTimeImmutable $now): float
    {
        if (null === $this->oldest) {
            return 0.0;
        }

        return max(0.0, (float) $now->format('U.u') - (float) $this->oldest->format('U.u'));
    }
}
