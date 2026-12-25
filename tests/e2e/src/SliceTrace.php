<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The steps of the vertical slice in the trace of an audit entry: the request of web to identity, the start of the
 * workflow that provisions the tenant, its run and its activities with their writes to OpenFGA, the send of each audit
 * event by identity-relay and its processing by audit-consumer, both children of the request or the activity of identity
 * that wrote the event, and the entry that audit records while it processes the event. An event may be sent and
 * delivered, and an activity tried, more than once.
 */
final class SliceTrace
{
    public const string AUDIT_TOPIC = 'audit.events.v1';
    public const string WORKFLOW = 'tenant-provisioning';
    /** The activities of the workflow, each with whether it writes to OpenFGA. */
    public const array ACTIVITIES = ['create-owner' => false, 'grant-access' => true, 'create-default-roles' => false, 'activate' => false];

    /**
     * What $trace lacks of the slice, one line each.
     *
     * @return list<string>
     */
    public static function gaps(Trace $trace): array
    {
        $gaps = [];
        foreach ($trace->spans as $span) {
            if ($trace->id !== $span->traceId) {
                $gaps[] = sprintf('%s belongs to the trace %s', $span->describe(), $span->traceId);
            }
        }
        $processes = $trace->spans('audit', 'consumer', 'process ' . self::AUDIT_TOPIC);
        $sends = $trace->spans('identity', 'producer', 'send ' . self::AUDIT_TOPIC);
        if ([] === $processes) {
            $gaps[] = sprintf('no consumer span "process %s" of audit', self::AUDIT_TOPIC);
        }
        $processed = self::events($processes);
        $sent = self::events($sends);
        if ($processed !== $sent) {
            $gaps[] = sprintf('the events of the consumer spans of audit, [%s], are not those of the producer spans "send %s" of identity, [%s]', implode(', ', $processed), self::AUDIT_TOPIC, implode(', ', $sent));
        }
        $requests = [];
        $written = [];
        foreach ([...$sends, ...$processes] as $span) {
            $writer = self::writer($trace, $span);
            if (null === $writer) {
                $gaps[] = sprintf('%s is below no request and no activity of identity', $span->describe());
            } elseif ('server' === $writer->kind()) {
                $requests[$writer->id] = $writer;
            } else {
                $written[$writer->name] = true;
            }
        }
        if (!isset($written['run ' . self::WORKFLOW . '.activate'])) {
            $gaps[] = 'no audit event of the activity activate';
        }
        $inserts = $trace->spans('audit', 'client', 'INSERT audit_entry');
        foreach ($processed as $event) {
            $recorded = array_filter(
                $processes,
                static fn(Span $process): bool => $event === $process->tag('cloudevents.event_id')
                    && [] !== array_filter($inserts, static fn(Span $insert): bool => $trace->isBelow($insert, $process)),
            );
            if ([] === $recorded) {
                $gaps[] = sprintf('no span "INSERT audit_entry" of audit below a consumer span of the event %s', $event);
            }
        }
        if (count($requests) > 1) {
            $gaps[] = sprintf('the events come from %d requests of identity', count($requests));
        }
        foreach ($requests as $request) {
            $call = null === $request->parentId ? null : $trace->span($request->parentId);
            $origin = null === $call?->parentId ? null : $trace->span($call->parentId);
            if (null === $call || 'web' !== $call->service || 'client' !== $call->kind()
                || null === $origin || 'web' !== $origin->service || 'server' !== $origin->kind() || null !== $origin->parentId) {
                $gaps[] = sprintf('%s is no call of the request of web that started the trace', $request->describe());
            }
        }

        return [...$gaps, ...self::workflowGaps($trace, $requests)];
    }

    /**
     * What $trace lacks of the workflow that one of $requests of identity asked for.
     *
     * @param array<string, Span> $requests
     *
     * @return list<string>
     */
    private static function workflowGaps(Trace $trace, array $requests): array
    {
        $gaps = [];
        $below = static fn(Span $span): bool => array_any($requests, static fn(Span $request): bool => $trace->isBelow($span, $request));
        if (!array_any($trace->spans('identity', 'producer', 'start ' . self::WORKFLOW), $below)) {
            $gaps[] = sprintf('no span "start %s" of identity below the request', self::WORKFLOW);
        }
        $runs = $trace->spans('identity', 'internal', 'workflow ' . self::WORKFLOW);
        if (1 !== count($runs) || !$below($runs[0])) {
            return [...$gaps, sprintf('%d spans "workflow %s" of identity, not one below the request', count($runs), self::WORKFLOW)];
        }
        foreach (self::ACTIVITIES as $activity => $writesTuples) {
            $attempts = array_filter(
                $trace->spans('identity', 'consumer', sprintf('run %s.%s', self::WORKFLOW, $activity)),
                static fn(Span $span): bool => $runs[0]->id === $span->parentId,
            );
            if ([] === $attempts) {
                $gaps[] = sprintf('no span of the activity %s below that of the workflow', $activity);
            } elseif ($writesTuples && !array_any(
                $trace->spans('identity', 'client'),
                static fn(Span $call): bool => 1 === preg_match('#/stores/[^/]+/write$#D', $call->tag('url.full') ?? '')
                    && array_any($attempts, static fn(Span $attempt): bool => $trace->isBelow($call, $attempt)),
            )) {
                $gaps[] = sprintf('no write to OpenFGA below the activity %s', $activity);
            }
        }

        return $gaps;
    }

    /**
     * The request or the activity of identity whose transaction wrote the event of $span: its nearest ancestor of either.
     */
    private static function writer(Trace $trace, Span $span): ?Span
    {
        $seen = [];
        for ($id = $span->parentId; null !== $id && !isset($seen[$id]); $id = $ancestor->parentId) {
            $seen[$id] = true;
            $ancestor = $trace->span($id);
            if (null === $ancestor || 'identity' !== $ancestor->service) {
                return null;
            }
            if ('server' === $ancestor->kind() || ('consumer' === $ancestor->kind() && str_starts_with($ancestor->name, 'run '))) {
                return $ancestor;
            }
        }

        return null;
    }

    /**
     * The distinct event ids of $spans, sorted.
     *
     * @param list<Span> $spans
     *
     * @return list<string>
     */
    private static function events(array $spans): array
    {
        $ids = array_values(array_unique(array_map(static fn(Span $span): string => (string) $span->tag('cloudevents.event_id'), $spans)));
        sort($ids);

        return $ids;
    }
}
