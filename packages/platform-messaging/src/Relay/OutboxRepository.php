<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

/**
 * The outbox of every tenant of the service and its facts of the cell, which have none, as the relay reads and clears
 * it.
 */
interface OutboxRepository
{
    /**
     * The unpublished events with the lowest positions, in the order of their positions.
     *
     * @return list<PendingEvent>
     */
    #[CrossTenant(reason: 'The relay publishes the events of every tenant of the service in the order they were written.')]
    public function pending(int $limit): array;

    /**
     * Marks the events at these positions published, once the broker confirmed them.
     *
     * @param non-empty-list<int> $positions
     */
    #[CrossTenant(reason: 'One batch of the relay holds the events of several tenants.')]
    public function markPublished(array $positions): void;

    /**
     * Deletes the events marked published and answers how many.
     */
    #[CrossTenant(reason: 'The relay clears the published events of every tenant.')]
    public function deletePublished(): int;

    #[CrossTenant(reason: 'The lag of the relay is that of the whole outbox.')]
    public function backlog(): Backlog;
}
