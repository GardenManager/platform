<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Observability\Trace\TraceParent;

/**
 * A run of a workflow in the process that runs its code.
 */
final readonly class WorkflowRun
{
    /**
     * @param TraceParent|null $parent    the trace context the run was started in
     * @param TraceParent|null $span      the span of the run, which ends with it, in the trace of $parent
     * @param int              $startedAt nanoseconds since the epoch
     */
    public function __construct(
        public ?TraceParent $parent,
        public ?TraceParent $span,
        public ?string $tenantId,
        public int $startedAt,
    ) {}

    /**
     * The id of the span of a run, the same in every process that runs or replays its code.
     */
    public static function spanId(string $runId): string
    {
        return substr(hash('sha256', $runId), 0, 16);
    }
}
