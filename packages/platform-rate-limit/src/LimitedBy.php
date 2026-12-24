<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

/**
 * Whose requests a limiter counts together.
 */
enum LimitedBy: string
{
    /** The address of the client, for a route that needs no login; an IPv6 client counts by its /64 network. */
    case Address = 'address';
    /** The authenticated principal. */
    case Principal = 'principal';
}
