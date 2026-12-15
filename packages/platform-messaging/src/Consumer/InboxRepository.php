<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;

/**
 * The events a service has processed, in the transaction that processed them.
 */
interface InboxRepository
{
    /**
     * Records the event of a tenant in the open tenant transaction; false when the inbox already holds it.
     */
    public function claim(Ulid $tenantId, Ulid $eventId, string $type): bool;

    /**
     * Records a fact of the cell, which belongs to no tenant, in the open transaction outside every tenant; false when
     * the inbox already holds it.
     */
    #[CrossTenant(reason: 'A fact of the cell belongs to no tenant; its row has none, and only a transaction outside every tenant sees it.')]
    public function claimTenantLess(Ulid $eventId, string $type): bool;
}
