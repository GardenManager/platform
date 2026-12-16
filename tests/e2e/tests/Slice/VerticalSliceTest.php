<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Slice;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Span;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use GardenManager\E2e\Trace;
use GardenManager\E2e\Traces;
use Playwright\Assertions\Failure\AssertionException;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;

/**
 * The vertical slice: a new user signs in through the provider and creates a tenant in web; identity writes the change
 * and its audit event to its outbox, identity-relay sends the event to Kafka, audit-consumer records it in the audit
 * log of the tenant, and web shows the entry, whose trace holds every step and opens in Grafana.
 */
final class VerticalSliceTest extends TenancyTestCase
{
    private const string AUDIT_TOPIC = 'audit.events.v1';

    public function testATenantCreatedInWebReachesItsAuditLogInOneTraceThroughKafka(): void
    {
        [$page] = $this->signUp($this->newUser('Jordan Example'));
        $tenant = $this->createTenant($page, 'Jordan Gardens', 'Jordan Allotment');

        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $entry = $this->creationOf($page, $tenant);

        $link = $entry->locator('[data-test="entry-trace"]');
        $traceId = (string) $link->getAttribute('data-trace-id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $traceId);
        $trace = $this->slice($traceId);
        self::assertSame([], self::gaps($trace));

        $grafana = $page->context()->waitForPopup(static function () use ($link): void {
            $link->click();
        });
        $grafana->waitForURL(self::origin((string) $link->getAttribute('href')) . '/explore?**');
        $this->shown($grafana, $traceId);
        $this->expect($grafana->getByText('identity', ['exact' => true])->first())->toBeVisible();
        $grafana->close();
    }

    /**
     * Reloads the audit log on $page until it shows the creation of $tenant, within the arrival bound; returns its row.
     */
    private function creationOf(PageInterface $page, string $tenant): LocatorInterface
    {
        $row = $page->locator(sprintf(
            'tr:has([data-test="entry-resource"][data-resource-type="identity.tenant"] [data-test="entry-resource-id"]:text-is("%s")):has([data-test="entry-action"][data-action="create"])',
            $tenant,
        ));
        $attempt = 0;

        return Arrival::await(
            static function () use ($page, $row, &$attempt): ?LocatorInterface {
                if ($attempt++ > 0) {
                    $page->reload();
                }

                return $row->count() > 0 ? $row->first() : null;
            },
            static fn(int $seconds): string => sprintf('No audit entry of the creation of tenant %s (identity.tenant, create) in the audit log after %d s.', $tenant, $seconds),
        );
    }

    /**
     * Reads the trace $traceId until it holds every step of the slice, within the arrival bound; the last answer of
     * the trace API is kept among the artifacts if the test does not pass.
     */
    private function slice(string $traceId): Trace
    {
        $gaps = ['the trace API holds none of its spans'];

        return Arrival::await(
            function () use ($traceId, &$gaps): ?Trace {
                $trace = Traces::find($traceId);
                if (null === $trace) {
                    return null;
                }
                $this->keepOnFailure('trace.json', $trace->json);
                $gaps = self::gaps($trace);

                return [] === $gaps ? $trace : null;
            },
            static function (int $seconds) use ($traceId, &$gaps): string {
                return sprintf("The trace %s does not show the slice after %d s:\n- %s", $traceId, $seconds, implode("\n- ", $gaps));
            },
        );
    }

    /**
     * What the trace lacks of the slice: the request of web to identity, the send of each audit event by
     * identity-relay and its processing by audit-consumer, both children of the request of identity, and the entry
     * that audit records while it processes the event.
     *
     * @return list<string>
     */
    private static function gaps(Trace $trace): array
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
        foreach ($processes as $process) {
            $records = array_filter($trace->spans('audit', 'client', 'INSERT audit_entry'), static fn(Span $insert): bool => $trace->isBelow($insert, $process));
            if ([] === $records) {
                $gaps[] = sprintf('no span "INSERT audit_entry" of audit below %s', $process->describe());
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
     * The event ids of $spans, sorted.
     *
     * @param list<Span> $spans
     *
     * @return list<string>
     */
    private static function events(array $spans): array
    {
        $ids = array_map(static fn(Span $span): string => (string) $span->tag('cloudevents.event_id'), $spans);
        sort($ids);

        return $ids;
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            self::fail(sprintf('The trace link %s is no absolute URL.', $url));
        }

        return sprintf('%s://%s', $parts['scheme'], $parts['host']);
    }

    /**
     * Reloads Explore of Grafana until its trace view names $traceId, within the arrival bound.
     */
    private function shown(PageInterface $grafana, string $traceId): void
    {
        $attempt = 0;
        Arrival::await(
            function () use ($grafana, $traceId, &$attempt): ?true {
                if ($attempt++ > 0) {
                    $grafana->reload();
                }
                try {
                    $this->expect($grafana->getByRole('button', ['name' => $traceId, 'exact' => true]))->withTimeout(5_000)->toBeVisible();
                } catch (AssertionException) {
                    return null;
                }

                return true;
            },
            static fn(int $seconds): string => sprintf('Grafana does not show the trace %s after %d s.', $traceId, $seconds),
        );
    }
}
