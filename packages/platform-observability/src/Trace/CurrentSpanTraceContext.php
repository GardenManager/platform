<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Trace;

use OpenTelemetry\API\Trace\Span;

/**
 * The trace context of the current OpenTelemetry span: during a request, the span of the request or of the call in
 * progress.
 */
final class CurrentSpanTraceContext implements TraceContext
{
    public function traceParent(): ?TraceParent
    {
        $context = Span::getCurrent()->getContext();
        if (!$context->isValid()) {
            return null;
        }

        return new TraceParent($context->getTraceId(), $context->getSpanId(), $context->getTraceFlags());
    }

    public function traceState(): ?string
    {
        $state = Span::getCurrent()->getContext()->getTraceState()?->toString() ?? '';

        return '' === $state ? null : $state;
    }
}
