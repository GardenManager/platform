<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Trace;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The trace context of the main request: it continues the trace of a valid incoming traceparent header with a new
 * parent id and keeps its tracestate, and otherwise starts a new trace without a tracestate. Outside a request, or
 * before one, it is a new trace. Reset after every request, so that a worker never carries one request's trace into
 * the next.
 */
final class RequestTraceContext implements TraceContext, ResetInterface
{
    public const int PRIORITY = 512;
    /** The length up to which the specification asks every participant to pass a tracestate on. */
    public const int MAX_STATE_LENGTH = 512;

    private ?TraceParent $traceParent = null;
    private ?string $traceState = null;

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getRequest()->headers;
        $parents = $headers->all(TraceParent::HEADER);
        $incoming = 1 === count($parents) && is_string($parents[0]) ? TraceParent::fromHeader($parents[0]) : null;

        $this->traceParent = $incoming?->child() ?? TraceParent::newTrace();
        $this->traceState = null === $incoming ? null : self::joinedState($headers->all(self::STATE_HEADER));
    }

    public function traceParent(): TraceParent
    {
        return $this->traceParent ??= TraceParent::newTrace();
    }

    public function traceState(): ?string
    {
        return $this->traceState;
    }

    public function reset(): void
    {
        $this->traceParent = null;
        $this->traceState = null;
    }

    /**
     * The tracestate headers joined into one value, or null when there is none or it is too long or not printable.
     *
     * @param list<string|null> $values
     */
    private static function joinedState(array $values): ?string
    {
        $state = trim(implode(',', array_filter($values, is_string(...))), " \t,");
        if ('' === $state || strlen($state) > self::MAX_STATE_LENGTH || 1 !== preg_match('/^[\x20-\x7e]+$/', $state)) {
            return null;
        }

        return $state;
    }
}
