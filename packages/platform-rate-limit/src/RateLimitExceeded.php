<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * A request over a limit: the 429 `too-many-requests` problem of an API, with the seconds to wait in Retry-After.
 */
final class RateLimitExceeded extends TooManyRequestsHttpException
{
    /**
     * @param int $seconds until the window ends, at least 1
     */
    public function __construct(
        public readonly string $limiter,
        public readonly int $seconds,
    ) {
        parent::__construct($seconds, sprintf('The limit "%s" is reached for %d more seconds.', $limiter, $seconds));
    }
}
