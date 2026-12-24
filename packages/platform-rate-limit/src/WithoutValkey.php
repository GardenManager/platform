<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

/**
 * What a limiter does with a request that Valkey does not count.
 */
enum WithoutValkey: string
{
    /** Lets it pass without a limit. */
    case Allow = 'allow';
    /** Refuses it with a 503. */
    case Refuse = 'refuse';
}
