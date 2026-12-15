<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateTimeImmutable;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

/**
 * The inbox rows of every tenant, which the consumer deletes once no redelivery can reach them.
 */
interface InboxRetentionRepository
{
    /**
     * Deletes at most $limit rows processed before $before and answers how many.
     */
    #[CrossTenant(reason: 'The retention of the inbox is that of the service, whatever the tenant of a row.')]
    public function prune(DateTimeImmutable $before, int $limit): int;
}
