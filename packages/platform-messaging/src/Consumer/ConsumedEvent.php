<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateTimeImmutable;
use stdClass;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;

/**
 * An event that passed the schema of its type, with its data projected onto the fields that schema declares. A fact of
 * the cell has no tenant; the time is that of the envelope, absent where the schema of the type allows it.
 */
final readonly class ConsumedEvent
{
    private const string USER = 'user:';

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

    /**
     * The user for whom a service handles the event: the one it was made on behalf of, else its actor when that is a
     * user, so that the user stays named through every service the events pass; null for an event of a service alone.
     */
    public function user(): ?UuidV5
    {
        $principal = $this->onBehalfOf ?? $this->actor;

        return str_starts_with($principal, self::USER) ? new UuidV5(substr($principal, strlen(self::USER))) : null;
    }
}
