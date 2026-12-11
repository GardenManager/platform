<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Trace;

/**
 * The W3C trace context of the work in progress, such as the current request: what a log line or an error page names
 * as its trace.
 */
interface TraceContext
{
    public const string STATE_HEADER = 'tracestate';

    /**
     * The trace and the id of the current span, or null when nothing is traced.
     */
    public function traceParent(): ?TraceParent;

    /**
     * The tracestate of the current span, or null when there is none.
     */
    public function traceState(): ?string;
}
