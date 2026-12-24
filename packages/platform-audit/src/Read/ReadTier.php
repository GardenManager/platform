<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

/**
 * How a read reached the audit log: in the transaction of its request, or best effort after its answer.
 */
enum ReadTier: string
{
    case Sensitive = 'sensitive';
    case Standard = 'standard';
}
