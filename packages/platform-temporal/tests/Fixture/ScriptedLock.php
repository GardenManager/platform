<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Closure;
use GardenManager\Platform\Messaging\Relay\LeaderLock;

/**
 * A leader lock that another starter holds while $free is false.
 */
final class ScriptedLock implements LeaderLock
{
    public bool $free = true;
    public bool $held = false;
    public int $attempts = 0;
    public int $losses = 0;
    /** @var Closure(): void|null */
    public ?Closure $beforeAcquire = null;

    public function acquire(): bool
    {
        ++$this->attempts;
        if (null !== $this->beforeAcquire) {
            ($this->beforeAcquire)();
        }

        return $this->held = $this->held || $this->free;
    }

    public function held(): bool
    {
        return $this->held;
    }

    public function release(): void
    {
        $this->held = false;
    }

    public function lose(): void
    {
        ++$this->losses;
        $this->held = false;
    }
}
