<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

/**
 * The workflows that the commands of every tenant asked for and that are not started yet.
 */
interface StartRepository
{
    /**
     * Those whose next attempt is due at $now, in the order they were written.
     *
     * @return list<PendingStart>
     */
    #[CrossTenant(reason: 'The starter starts the workflows of every tenant of the service.')]
    public function due(DateTimeImmutable $now, int $limit): array;

    /**
     * Removes a start that Temporal confirmed.
     */
    #[CrossTenant(reason: 'The starter starts the workflows of every tenant of the service.')]
    public function confirm(PendingStart $start): void;

    /**
     * Counts a refusal with its reason and lets the start wait until $nextAttempt or up to a second longer.
     */
    #[CrossTenant(reason: 'The starter starts the workflows of every tenant of the service.')]
    public function postpone(PendingStart $start, DateTimeImmutable $nextAttempt, string $reason): void;

    #[CrossTenant(reason: 'The lag of the starter is that of every tenant.')]
    public function backlog(): Backlog;
}
