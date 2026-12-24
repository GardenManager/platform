<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use DateTimeImmutable;
use Symfony\Component\Uid\Ulid;

/**
 * A structured CloudEvent as the JSON that Kafka gets, with what its record and its outbox row need beside it.
 */
final readonly class EncodedEvent
{
    public function __construct(
        public Ulid $id,
        public ?Ulid $tenantId,
        public string $type,
        public string $topic,
        public string $aggregateType,
        public Ulid $aggregateId,
        public int $aggregateVersion,
        public string $traceparent,
        public DateTimeImmutable $createdAt,
        public string $payload,
    ) {}

    /**
     * The Kafka key of the event, its subject.
     */
    public function key(): string
    {
        return $this->aggregateId->toRfc4122();
    }
}
