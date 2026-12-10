<?php

declare(strict_types=1);

namespace Fixture\Platform\Sample\Clock;

use DateTimeImmutable;

final readonly class FrozenClock implements Clock
{
    public function __construct(
        private DateTimeImmutable $now,
    ) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
