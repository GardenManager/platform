<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Symfony\Component\Uid\Ulid;

/**
 * The events a service has processed, in the tenant transaction that processed them.
 */
interface InboxRepository
{
    /**
     * Records the event in the open tenant transaction; false when the inbox already holds it.
     */
    public function claim(Ulid $tenantId, Ulid $eventId, string $type): bool;
}
