<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use Temporal\Interceptor\Trait\WorkflowClientCallsInterceptorTrait;
use Temporal\Interceptor\WorkflowClient\StartInput;
use Temporal\Interceptor\WorkflowClientCallsInterceptor;
use Temporal\Workflow\WorkflowExecution;

/**
 * Starts a workflow in the trace of the command that asked for it.
 */
final readonly class StartTraceInterceptor implements WorkflowClientCallsInterceptor
{
    use WorkflowClientCallsInterceptorTrait;

    public function __construct(private string $traceparent) {}

    public function start(StartInput $input, callable $next): WorkflowExecution
    {
        return $next($input->with(header: TraceHeader::write($input->header, $this->traceparent)));
    }
}
