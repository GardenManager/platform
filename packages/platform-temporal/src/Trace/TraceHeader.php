<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use Temporal\Interceptor\HeaderInterface;

/**
 * The trace context in the header of a workflow, which the SDK passes on to its activities, its child workflows and
 * the run that continues it. The name and the form are those of the OpenTelemetry interceptors of the Temporal SDKs.
 */
final readonly class TraceHeader
{
    public const string NAME = '_tracer-data';

    public static function write(HeaderInterface $header, string $traceparent): HeaderInterface
    {
        return $header->withValue(self::NAME, ['traceparent' => $traceparent]);
    }

    public static function read(HeaderInterface $header): ?string
    {
        $carrier = $header->getValue(self::NAME, 'array');
        $traceparent = is_array($carrier) ? $carrier['traceparent'] ?? null : null;

        return is_string($traceparent) ? $traceparent : null;
    }
}
