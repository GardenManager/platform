<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The steps of the vertical slice in the trace of an audit entry: the request of web to identity, the send of each
 * audit event by identity-relay and its processing by audit-consumer, both children of the request of identity that
 * wrote the event, and the entry that audit records while it processes the event. An event may be sent and delivered
 * more than once.
 */
final class SliceTrace
{
    public const string AUDIT_TOPIC = 'audit.events.v1';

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
        foreach ([...$sends, ...$processes] as $span) {
            $parent = null === $span->parentId ? null : $trace->span($span->parentId);
            if (null === $parent || 'identity' !== $parent->service || 'server' !== $parent->kind()) {
                $gaps[] = sprintf('the parent of %s is no server span of identity', $span->describe());
            } else {
                $requests[$parent->id] = $parent;
            }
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

        return $gaps;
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
