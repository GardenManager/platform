<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit;

/**
 * What a command did to an audited resource.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}
