<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateTimeImmutable;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * An event that passed the schema of its type, with its data projected onto the fields that schema declares. A fact of
 * the cell has no tenant; the time is that of the envelope, absent where the schema of the type allows it.
 */
final readonly class ConsumedEvent
{
    public function __construct(
        public Ulid $id,
        public string $type,
        public ?Ulid $tenantId,
        public Ulid $aggregateId,
        public int $aggregateVersion,
        public string $actor,
        public ?string $onBehalfOf,
        public string $traceparent,
        public ?DateTimeImmutable $time,
        public stdClass $data,
        public Record $record,
    ) {}
}
