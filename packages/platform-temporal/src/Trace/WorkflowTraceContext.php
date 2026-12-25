<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\Observability\Trace\TraceParent;

/**
 * In the code of a workflow, which runs in no span, the span of its run; elsewhere the trace context it decorates.
 */
final readonly class WorkflowTraceContext implements TraceContext
{
    public function __construct(
        private TraceContext $context,
        private WorkflowRuns $runs,
    ) {}

    public function traceParent(): ?TraceParent
    {
        return $this->context->traceParent() ?? $this->runs->current()?->span;
    }

    public function traceState(): ?string
    {
        return $this->context->traceState();
    }
}
