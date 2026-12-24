<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use Symfony\Component\Uid\AbstractUid;

/**
 * The resource of an API Platform operation that is a read: it tells the audit log which resources it shows.
 */
interface ReportsRead
{
    /**
     * @return list<AbstractUid> the id of every resource in the answer
     */
    public function readIds(): array;
}
