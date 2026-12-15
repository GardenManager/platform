<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Relay;

use GardenManager\Platform\Messaging\Relay\LeaderLock;

/**
 * A leader lock whose availability a test decides: another relay holds it while $free is false.
 */
final class ScriptedLock implements LeaderLock
{
    public bool $free = true;
    public bool $held = false;
    public int $attempts = 0;
    public int $releases = 0;
    public int $losses = 0;

    public function acquire(): bool
    {
        ++$this->attempts;
        if (!$this->held && $this->free) {
            $this->held = true;
            $this->free = false;
        }

        return $this->held;
    }

    public function held(): bool
    {
        return $this->held;
    }

    /**
     * Another relay takes the lock, as after the session of this one ended.
     */
    public function takeAway(): void
    {
        $this->held = false;
        $this->free = false;
    }

    public function release(): void
    {
        if ($this->held) {
            ++$this->releases;
            $this->held = false;
            $this->free = true;
        }
    }

    public function lose(): void
    {
        ++$this->losses;
        if ($this->held) {
            $this->held = false;
            $this->free = true;
        }
    }
}
