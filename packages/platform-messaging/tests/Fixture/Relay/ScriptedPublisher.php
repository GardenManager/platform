<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Relay;

use Closure;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use GardenManager\Platform\Messaging\Relay\Publisher;
use GardenManager\Platform\Messaging\Relay\PublishFailed;
use Symfony\Component\Clock\MockClock;

/**
 * A broker in memory: it confirms what it receives unless it is down or an error is scripted for a position, and a
 * wait for reports takes the time of the clock while it is down.
 */
final class ScriptedPublisher implements Publisher
{
    /** @var list<int> the positions in the order they were sent */
    public array $sent = [];
    /** @var array<int, int> the error of the next report of a position, used once */
    public array $errors = [];
    /** @var array<int, true> the positions the producer refuses once */
    public array $refusals = [];
    /** the moment, in milliseconds of the clock, until which the broker does not answer */
    public int $downUntil = 0;
    public int $restarts = 0;
    public int $polls = 0;
    public int $abandoned = 0;
    /** @var Closure(self): void|null runs before each wait */
    public ?Closure $beforeWait = null;
    /** @var Closure(PendingEvent): void|null runs before each send */
    public ?Closure $beforeSend = null;
    /** @var array<int, true> */
    private array $outstanding = [];

    public function __construct(private readonly MockClock $clock) {}

    public function down(int $milliseconds = PHP_INT_MAX): void
    {
        $this->downUntil = PHP_INT_MAX === $milliseconds ? PHP_INT_MAX : $this->now() + $milliseconds;
    }

    public function send(PendingEvent $event): void
    {
        if (null !== $this->beforeSend) {
            ($this->beforeSend)($event);
        }
        if (isset($this->refusals[$event->position])) {
            unset($this->refusals[$event->position]);

            throw new PublishFailed(sprintf('Refused %d.', $event->position));
        }
        $this->sent[] = $event->position;
        $this->outstanding[$event->position] = true;
    }

    public function wait(int $milliseconds): array
    {
        if (null !== $this->beforeWait) {
            ($this->beforeWait)($this);
        }
        if ([] === $this->outstanding) {
            return [];
        }
        if ($this->now() < $this->downUntil) {
            $this->clock->sleep(min($milliseconds, max(0, $this->downUntil - $this->now())) / 1000);
            if ($this->now() < $this->downUntil) {
                return [];
            }
        }
        $reports = [];
        foreach (array_keys($this->outstanding) as $position) {
            $reports[$position] = $this->errors[$position] ?? 0;
            unset($this->errors[$position]);
        }
        $this->outstanding = [];

        return $reports;
    }

    public function outstanding(): int
    {
        return count($this->outstanding);
    }

    public function poll(): void
    {
        ++$this->polls;
    }

    public function abandon(): array
    {
        $reports = array_fill_keys(array_keys($this->outstanding), RD_KAFKA_RESP_ERR__PURGE_QUEUE);
        $this->abandoned += count($reports);
        $this->outstanding = [];

        return $reports;
    }

    public function restart(): void
    {
        $this->abandon();
        ++$this->restarts;
    }

    private function now(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + (int) $now->format('v');
    }
}
