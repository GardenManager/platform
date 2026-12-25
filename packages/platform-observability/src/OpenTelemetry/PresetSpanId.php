<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use Closure;
use GardenManager\PHPStan\WorkerState;
use OpenTelemetry\SDK\Trace\IdGeneratorInterface;
use OpenTelemetry\SDK\Trace\RandomIdGenerator;
use OpenTelemetry\SDK\Trace\RandomTraceIdGeneratorInterface;

/**
 * Random ids, but for the span that during() starts: a span that ends in another process than the one that named it as
 * a parent, such as that of a workflow, gets an id both processes know.
 */
#[WorkerState(reason: 'The id is set for the call of during() only.')]
final class PresetSpanId implements RandomTraceIdGeneratorInterface
{
    private static ?string $next = null;

    public function __construct(private readonly IdGeneratorInterface $random = new RandomIdGenerator()) {}

    /**
     * @template T
     *
     * @param string       $spanId 16 lowercase hexadecimal digits, not all zero
     * @param Closure(): T $start  starts one span
     *
     * @return T
     */
    public static function during(string $spanId, Closure $start): mixed
    {
        self::$next = $spanId;
        try {
            return $start();
        } finally {
            self::$next = null;
        }
    }

    public function generateTraceId(): string
    {
        return $this->random->generateTraceId();
    }

    public function generateSpanId(): string
    {
        return self::$next ?? $this->random->generateSpanId();
    }
}
