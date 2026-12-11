<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Trace;

/**
 * The W3C trace context of the work in progress, such as the current request: the calls it makes are its children.
 */
interface TraceContext
{
    public const string STATE_HEADER = 'tracestate';

    public function traceParent(): TraceParent;

    /**
     * The tracestate header to pass on unchanged, or null when there is none.
     */
    public function traceState(): ?string;
}
