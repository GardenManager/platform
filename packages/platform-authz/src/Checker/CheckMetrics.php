<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Authz\Consistency;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The checks of the permission checker: `authz.checks` by source (memo or openfga), outcome (allowed, denied,
 * unavailable or refused) and, for a call, its consistency; and `authz.check.duration` of every call of OpenFGA.
 */
final readonly class CheckMetrics
{
    public const string CHECKS = 'authz.checks';
    public const string DURATION = 'authz.check.duration';

    public const string MEMO = 'memo';
    public const string OPENFGA = 'openfga';
    public const string UNAVAILABLE = 'unavailable';
    public const string REFUSED = 'refused';

    /** Seconds; a cached check takes about a millisecond, the timeout of a call one second. */
    private const array BOUNDARIES = [0.0005, 0.001, 0.002, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0];

    private CounterInterface $checks;
    private HistogramInterface $duration;

    public function __construct(MeterProviderInterface $meters)
    {
        $meter = $meters->getMeter('garden-manager/authz');
        $this->checks = $meter->createCounter(self::CHECKS, '{check}', 'Permission checks, answered by the memo of the request or by OpenFGA');
        $this->duration = $meter->createHistogram(self::DURATION, 's', 'Duration of the checks that called OpenFGA', ['ExplicitBucketBoundaries' => self::BOUNDARIES]);
    }

    public function remembered(bool $allowed): void
    {
        $this->checks->add(1, ['source' => self::MEMO, 'outcome' => self::outcome($allowed)]);
    }

    /**
     * @param bool|self::UNAVAILABLE|self::REFUSED $outcome whether OpenFGA allowed the check, or why it gave no answer
     */
    public function called(bool|string $outcome, Consistency $consistency, float $seconds): void
    {
        $attributes = ['outcome' => is_bool($outcome) ? self::outcome($outcome) : $outcome, 'consistency' => strtolower($consistency->value)];
        $this->checks->add(1, ['source' => self::OPENFGA, ...$attributes]);
        $this->duration->record($seconds, $attributes);
    }

    private static function outcome(bool $allowed): string
    {
        return $allowed ? 'allowed' : 'denied';
    }
}
