<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Relay;

use Closure;
use GardenManager\Platform\Messaging\Relay\LeaderLock;
use Throwable;

/**
 * A leader lock whose availability a test decides: another relay holds it while $free is false. A hook runs before
 * each query of the database, which a failure of the database throws from.
 */
final class ScriptedLock implements LeaderLock
{
    public bool $free = true;
    public bool $held = false;
    public int $attempts = 0;
    public int $releases = 0;
    public int $losses = 0;
    /** @var Closure(string): void|null runs before acquire() and held() ask the database, with the name of the method */
    public ?Closure $beforeQuery = null;

    public function acquire(): bool
    {
        ++$this->attempts;
        if (!$this->held && null !== $this->beforeQuery) {
            ($this->beforeQuery)('acquire');
        }
        if (!$this->held && $this->free) {
            $this->held = true;
            $this->free = false;
        }

        return $this->held;
    }

    public function held(): bool
    {
        if ($this->held && null !== $this->beforeQuery) {
            try {
                ($this->beforeQuery)('held');
            } catch (Throwable $exception) {
                $this->lose();

                throw $exception;
            }
        }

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
