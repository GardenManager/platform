<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use OpenTelemetry\API\Globals;

/**
 * The requests that a limiter refused or could not count, by limiter. A request within its limit is not counted.
 */
final readonly class RateLimitMetrics
{
    public const string REQUESTS = 'rate_limit.requests';
    /** Over the limit. */
    public const string REFUSED = 'refused';
    /** Valkey did not count it, and WithoutValkey decided. */
    public const string UNCOUNTED = 'uncounted';

    /**
     * @param self::REFUSED|self::UNCOUNTED $outcome
     */
    public function add(string $limiter, string $outcome): void
    {
        Globals::meterProvider()->getMeter('garden-manager/platform-rate-limit')
            ->createCounter(self::REQUESTS, '{request}', 'Requests that a limiter refused or could not count')
            ->add(1, ['limiter' => $limiter, 'outcome' => $outcome]);
    }
}
