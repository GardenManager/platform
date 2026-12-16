<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Relay;

use Closure;
use DateTimeImmutable;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Messaging\Relay\OutboxRepository;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use Symfony\Component\Uid\Ulid;

/**
 * An outbox in memory: the events by position, those marked published, and a hook that runs before each read.
 */
final class InMemoryOutbox implements OutboxRepository
{
    public const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    public const string PARENT_ID = '00f067aa0ba902b7';

    /** @var array<int, PendingEvent> */
    public array $events = [];
    /** @var list<int> */
    public array $marked = [];
    /** @var list<list<int>> the positions of each batch read */
    public array $reads = [];
    public int $deleted = 0;
    /** @var Closure(self): void|null runs before each read of the pending events */
    public ?Closure $beforeRead = null;
    /** @var Closure(): void|null runs before each read of the backlog */
    public ?Closure $beforeBacklog = null;

    public function add(int $position, DateTimeImmutable $createdAt, string $topic = 'audit.events.v1', ?Ulid $aggregate = null): PendingEvent
    {
        $id = new Ulid();
        $event = new PendingEvent($position, $id->toRfc4122(), $topic, ($aggregate ?? new Ulid())->toRfc4122(), '{"id":"' . $id->toBase32() . '"}', sprintf('00-%s-%s-01', self::TRACE_ID, self::PARENT_ID), $createdAt);
        $this->events[$position] = $event;

        return $event;
    }

    public function pending(int $limit): array
    {
        if (null !== $this->beforeRead) {
            ($this->beforeRead)($this);
        }
        $events = $this->events;
        ksort($events);
        $batch = array_slice(array_values(array_filter($events, fn(PendingEvent $event): bool => !in_array($event->position, $this->marked, true))), 0, $limit);
        $this->reads[] = array_map(static fn(PendingEvent $event): int => $event->position, $batch);

        return $batch;
    }

    public function markPublished(array $positions): void
    {
        foreach ($positions as $position) {
            if (isset($this->events[$position]) && !in_array($position, $this->marked, true)) {
                $this->marked[] = $position;
            }
        }
    }

    public function deletePublished(): int
    {
        $deleted = 0;
        foreach ($this->marked as $position) {
            if (isset($this->events[$position])) {
                unset($this->events[$position]);
                ++$deleted;
            }
        }
        $this->deleted += $deleted;

        return $deleted;
    }

    public function backlog(): Backlog
    {
        if (null !== $this->beforeBacklog) {
            ($this->beforeBacklog)();
        }
        $oldest = null;
        $count = 0;
        foreach ($this->events as $event) {
            if (!in_array($event->position, $this->marked, true)) {
                ++$count;
                $oldest = null === $oldest || $event->createdAt < $oldest ? $event->createdAt : $oldest;
            }
        }

        return new Backlog($count, $oldest);
    }
}
