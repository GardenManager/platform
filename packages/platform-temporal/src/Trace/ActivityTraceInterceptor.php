<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Temporal\Activity;
use Temporal\Interceptor\ActivityInbound\ActivityInput;
use Temporal\Interceptor\ActivityInboundInterceptor;
use Throwable;

/**
 * Runs each attempt of an activity in a span of its own, a child of that of its workflow, so that its commands can write
 * to the outbox, and counts the attempt. Without the OpenTelemetry SDK the span is that of the command that asked for the
 * workflow.
 */
final readonly class ActivityTraceInterceptor implements ActivityInboundInterceptor
{
    public function __construct(private WorkflowMetrics $metrics) {}

    public function handleActivityInbound(ActivityInput $input, callable $next): mixed
    {
        $traceparent = TraceHeader::read($input->header);
        $activity = Activity::getInfo();
        $workflowType = (string) $activity->workflowType?->name;
        $builder = Globals::tracerProvider()->getTracer('garden-manager/workflow-activity')
            ->spanBuilder('run ' . $activity->type->name)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent(TraceContextPropagator::getInstance()->extract(null === $traceparent ? [] : ['traceparent' => $traceparent]))
            ->setAttribute(SpanAttribute::WORKFLOW_TYPE, $workflowType)
            ->setAttribute(SpanAttribute::WORKFLOW_ID, $activity->workflowExecution?->getID())
            ->setAttribute(SpanAttribute::RUN_ID, $activity->workflowExecution?->getRunID())
            ->setAttribute(SpanAttribute::ACTIVITY_TYPE, $activity->type->name)
            ->setAttribute(SpanAttribute::ACTIVITY_ID, $activity->id)
            ->setAttribute(SpanAttribute::ATTEMPT, $activity->attempt);
        $tenantId = TenantHeader::read($input->header);
        if (null !== $tenantId) {
            $builder->setAttribute(SpanAttribute::TENANT_ID, $tenantId);
        }
        $span = $builder->startSpan();
        $scope = $span->activate();
        $failure = null;
        try {
            return $next($input);
        } catch (Throwable $failure) {
            $span->recordException($failure);
            $span->setStatus(StatusCode::STATUS_ERROR, $failure::class);

            throw $failure;
        } finally {
            $this->metrics->attempt($workflowType, $activity->type->name, $failure);
            $scope->detach();
            $span->end();
        }
    }
}
