<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Slice;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;
use GardenManager\E2e\SliceTrace;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use GardenManager\E2e\Trace;
use GardenManager\E2e\Traces;
use GardenManager\E2e\TracesUnavailable;
use Playwright\Assertions\Failure\AssertionException;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;

/**
 * The vertical slice: a new user signs in through the provider and creates a tenant in web; identity writes the change
 * and its audit event to its outbox, identity-relay sends the event to Kafka, audit-consumer records it in the audit
 * log of the tenant, and web shows the entry, whose trace holds every step and opens in Grafana, unless
 * OPEN_TRACE_LINK is false for a Grafana that the runner cannot open.
 */
final class VerticalSliceTest extends TenancyTestCase
{
    public function testATenantCreatedInWebReachesItsAuditLogInOneTraceThroughKafka(): void
    {
        [$page] = $this->signUp($this->newUser('Jordan Example'));
        $tenant = $this->createTenant($page, 'Jordan Gardens', 'Jordan Allotment');

        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $entry = $this->entryOf($page, $tenant, 'create');

        $link = $entry->locator('[data-test="entry-trace"]');
        $traceId = (string) $link->getAttribute('data-trace-id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $traceId);
        $trace = $this->slice($traceId);
        self::assertSame([], SliceTrace::gaps($trace));
        $activation = $this->entryOf($page, $tenant, 'update')->locator('[data-test="entry-trace"]');
        self::assertSame($traceId, $activation->getAttribute('data-trace-id'), 'The entry of the activation, which the workflow wrote, names another trace.');

        $href = (string) $link->getAttribute('href');
        $explore = self::explore($href);
        if (!Environment::opensTraceLinks()) {
            self::assertStringContainsString($traceId, rawurldecode($href), 'The trace link does not name the trace of the entry.');

            return;
        }
        $grafana = $page->context()->waitForPopup(static function () use ($link): void {
            $link->click();
        });
        $grafana->waitForURL($explore);
        $this->shown($grafana, $traceId);
        $this->expect($grafana->getByText('identity', ['exact' => true])->first())->toBeVisible();
        $grafana->close();
    }

    /**
     * Reloads the audit log on $page until it shows the $action of $tenant, within the arrival bound; returns its row.
     */
    private function entryOf(PageInterface $page, string $tenant, string $action): LocatorInterface
    {
        $row = $page->locator(sprintf(
            'tr:has([data-test="entry-resource"][data-resource-type="identity.tenant"] [data-test="entry-resource-id"]:text-is("%s")):has([data-test="entry-action"][data-action="%s"])',
            $tenant,
            $action,
        ));
        $attempt = 0;

        return Arrival::await(
            static function () use ($page, $row, &$attempt): ?LocatorInterface {
                if ($attempt++ > 0) {
                    $page->reload();
                }

                return $row->count() > 0 ? $row->first() : null;
            },
            static fn(int $seconds): string => sprintf('No audit entry of the %s of tenant %s (identity.tenant, %s) in the audit log after %d s.', 'create' === $action ? 'creation' : 'activation', $tenant, $action, $seconds),
        );
    }

    /**
     * Reads the trace $traceId until it holds every step of the slice, within the arrival bound; the last answer of
     * the trace API is kept among the artifacts if the test does not pass.
     */
    private function slice(string $traceId): Trace
    {
        $gaps = [];

        return Arrival::await(
            function () use ($traceId, &$gaps): ?Trace {
                try {
                    $trace = Traces::find($traceId);
                } catch (TracesUnavailable $unavailable) {
                    $gaps = [$unavailable->getMessage()];

                    return null;
                }
                if (null === $trace) {
                    $gaps = ['the trace API holds none of its spans'];

                    return null;
                }
                $this->keepOnFailure('trace.json', $trace->json);
                $gaps = SliceTrace::gaps($trace);

                return [] === $gaps ? $trace : null;
            },
            static function (int $seconds) use ($traceId, &$gaps): string {
                return sprintf("The trace %s does not show the slice after %d s:\n- %s", $traceId, $seconds, implode("\n- ", $gaps));
            },
        );
    }

    /**
     * The pattern of the URLs of Explore of the Grafana that the trace link $href opens.
     */
    private static function explore(string $href): string
    {
        $explore = strpos($href, '/explore?');
        if (false === $explore) {
            self::fail(sprintf('The trace link %s does not open Explore of Grafana.', $href));
        }

        return substr($href, 0, $explore) . '/explore?**';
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
