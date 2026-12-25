<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Observability\OpenTelemetry\PresetSpanId;
use GardenManager\Platform\Observability\Trace\TraceParent;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use React\Promise\PromiseInterface;
use Temporal\Interceptor\Trait\WorkflowInboundCallsInterceptorTrait;
use Temporal\Interceptor\Trait\WorkflowOutboundCallsInterceptorTrait;
use Temporal\Interceptor\WorkflowInbound\WorkflowInput;
use Temporal\Interceptor\WorkflowInboundCallsInterceptor;
use Temporal\Interceptor\WorkflowOutboundCalls\CompleteInput;
use Temporal\Interceptor\WorkflowOutboundCalls\ContinueAsNewInput;
use Temporal\Interceptor\WorkflowOutboundCallsInterceptor;
use Temporal\Workflow;
use Throwable;

/**
 * Records one span for each run of a workflow, a child of the span that asked for it and the parent of its activities
 * and child workflows, and counts the run.
 *
 * The code of a workflow runs again from the start whenever another process takes the run up, so the span is made only
 * when the run ends, outside a replay, and its id follows from the run: the header names it as the parent before it
 * exists. A run that is terminated or times out ends without its code, and so without a span.
 */
final readonly class WorkflowTraceInterceptor implements WorkflowInboundCallsInterceptor, WorkflowOutboundCallsInterceptor
{
    use WorkflowInboundCallsInterceptorTrait;
    use WorkflowOutboundCallsInterceptorTrait;

    public function __construct(
        private WorkflowRuns $runs,
        private WorkflowMetrics $metrics,
    ) {}

    public function execute(WorkflowInput $input, callable $next): void
    {
        $traceparent = TraceHeader::read($input->header);
        $parent = null === $traceparent ? null : TraceParent::fromHeader($traceparent);
        $span = null;
        if (null !== $parent) {
            $span = self::tracer()->isEnabled() ? new TraceParent($parent->traceId, WorkflowRun::spanId((string) $input->info->execution->getRunID()), $parent->flags) : $parent;
            $input = $input->with(header: TraceHeader::write($input->header, $span->toHeader()));
        }
        // Temporal keeps the time of a task in whole seconds.
        $startedAt = $input->isReplaying ? Workflow::now()->getTimestamp() * 1_000_000_000 : Clock::getDefault()->now();
        $this->runs->start(new WorkflowRun($parent, $span, TenantHeader::read($input->header), $startedAt));

        $next($input);
    }

    // @phpstan-ignore missingType.generics, missingType.generics
    public function complete(CompleteInput $input, callable $next): PromiseInterface
    {
        $this->ended(WorkflowMetrics::outcome($input->failure), $input->failure);

        return $next($input);
    }

    // @phpstan-ignore missingType.generics, missingType.generics
    public function continueAsNew(ContinueAsNewInput $input, callable $next): PromiseInterface
    {
        $this->ended(WorkflowMetrics::CONTINUED);

        return $next($input);
    }

    private function ended(string $outcome, ?Throwable $failure = null): void
    {
        if (Workflow::isReplaying()) {
            return;
        }
        $info = Workflow::getInfo();
        $this->metrics->run($info->type->name, $outcome);
        $run = $this->runs->current();
        if (null === $run?->parent || null === $run->span) {
            return;
        }
        $builder = self::tracer()->spanBuilder('workflow ' . $info->type->name)
            ->setParent(TraceContextPropagator::getInstance()->extract(['traceparent' => $run->parent->toHeader()]))
            ->setStartTimestamp($run->startedAt)
            ->setAttribute(SpanAttribute::WORKFLOW_TYPE, $info->type->name)
            ->setAttribute(SpanAttribute::WORKFLOW_ID, $info->execution->getID())
            ->setAttribute(SpanAttribute::RUN_ID, $info->execution->getRunID())
            ->setAttribute(SpanAttribute::OUTCOME, $outcome);
        if (null !== $run->tenantId) {
            $builder->setAttribute(SpanAttribute::TENANT_ID, $run->tenantId);
        }
        $span = PresetSpanId::during($run->span->parentId, static fn(): SpanInterface => $builder->startSpan());
        if (null !== $failure) {
            $span->recordException($failure);
            $span->setStatus(StatusCode::STATUS_ERROR, $failure::class);
        }
        $span->end();
    }

    private static function tracer(): TracerInterface
    {
        return Globals::tracerProvider()->getTracer('garden-manager/workflow');
    }
}
