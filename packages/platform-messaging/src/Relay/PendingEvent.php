<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use DateTimeImmutable;

/**
 * An outbox row the relay has not published yet: the structured CloudEvent, its topic, its aggregate as the key and
 * the trace context of the command that emitted it.
 */
final readonly class PendingEvent
{
    public function __construct(
        public int $position,
        public string $id,
        public string $topic,
        public string $key,
        public string $payload,
        public string $traceparent,
        public DateTimeImmutable $createdAt,
    ) {}
}
