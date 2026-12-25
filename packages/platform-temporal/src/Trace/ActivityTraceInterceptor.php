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
 * Runs each activity in a span of the trace its workflow was started in, so that its commands can write to the outbox.
 * Without the OpenTelemetry SDK the span is that of the command that asked for the workflow.
 */
final readonly class ActivityTraceInterceptor implements ActivityInboundInterceptor
{
    public function handleActivityInbound(ActivityInput $input, callable $next): mixed
    {
        $traceparent = TraceHeader::read($input->header);
        $span = Globals::tracerProvider()->getTracer('garden-manager/workflow-activity')
            ->spanBuilder('run ' . Activity::getInfo()->type->name)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent(TraceContextPropagator::getInstance()->extract(null === $traceparent ? [] : ['traceparent' => $traceparent]))
            ->startSpan();
        $scope = $span->activate();
        try {
            return $next($input);
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
