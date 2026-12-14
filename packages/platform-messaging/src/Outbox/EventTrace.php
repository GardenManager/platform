<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use LogicException;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class EventTrace
{
    public function __construct(private RequestStack $requests) {}

    public function traceparent(): string
    {
        $request = $this->requests->getMainRequest();
        $context = Context::getCurrent();
        if ($request !== null) {
            // Symfony instrumentation stores the server span here before Messenger starts a child.
            $span = $request->attributes->get(SpanInterface::class);
            if (!$span instanceof SpanInterface) {
                throw new LogicException('Missing request span for the outbox.');
            }
            $context = $span->storeInContext($context);
        }
        $headers = [];
        TraceContextPropagator::getInstance()->inject($headers, context: $context);
        $traceparent = is_array($headers) ? ($headers['traceparent'] ?? null) : null;
        if (!is_string($traceparent)) {
            throw new LogicException('The outbox requires a valid trace context.');
        }

        return $traceparent;
    }
}
