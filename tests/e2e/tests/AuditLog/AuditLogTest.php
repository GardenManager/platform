<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\AuditLog;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Assertions\Failure\AssertionException;
use Playwright\Page\PageInterface;

/**
 * The audit log of a tenant in web, which reads the changes that identity made through its outbox, Kafka and the
 * consumer of audit, and links each to its trace in Grafana.
 */
final class AuditLogTest extends TenancyTestCase
{
    /** How long a change may take from identity to the audit log. */
    private const int ARRIVAL_SECONDS = 60;

    public function testTheAuditLogOfANewTenantShowsTheCreationOfTheTenantAndOfItsOwnerMembership(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Avery Example'));

        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, 2);

        self::assertSame(
            [['You', 'Created', 'Membership'], ['You', 'Created', 'Tenant']],
            self::rows($page, 'membership', 'tenant'),
        );
        $this->expect($page->locator('[data-test="entry-resource"][data-resource-type="identity.tenant"] [data-test="entry-resource-id"]'))->toHaveExactText($tenant);
        $changes = $page->locator('[data-test="entry-resource"][data-resource-type="identity.tenant"]')->locator('xpath=ancestor::tr[1]')->locator('[data-test="entry-changes"]');
        $changes->locator('summary')->click();
        $this->expect($changes->locator('[data-test="entry-changes-table"]'))->toBeVisible();
        $value = static fn(string $field): string => trim((string) $changes->locator(sprintf('[data-test="entry-changes-table"] tr[data-field="%s"] td[data-side="after"]', $field))->textContent());
        self::assertSame(['Masked', 'active'], [$value('name'), $value('status')]);
        self::assertSame([], Accessibility::violations($page));
    }

    public function testAFilterChangesTheUrlAndTheRowsAndAReloadShowsTheSameView(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Morgan Example'));
        $page->goto(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, 2);

        $page->locator('#resourceType')->fill('identity.membership');
        $this->testId($page, 'audit-log-filter')->click();

        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log?resourceType=identity.membership'));
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(1);
        $this->expect($this->testId($page, 'entry-resource'))->toHaveAttribute('data-resource-type', 'identity.membership');
        $filtered = self::ids($page);
        $page->reload();
        $this->expect($page->locator('#resourceType'))->toHaveValue('identity.membership');
        self::assertSame($filtered, self::ids($page));

        $this->testId($page, 'entry-actor')->click();
        $page->waitForURL('**/audit-log?actor=user*resourceType=identity.membership');
        self::assertSame($filtered, self::ids($page));
        $this->testId($page, 'audit-log-clear')->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(2);
    }

    public function testPagingForwardShowsEveryEntryOnce(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Quinn Example'));
        $page->goto(Environment::app('/t/' . $tenant . '/settings'));
        $renames = 19;
        for ($rename = 1; $rename <= $renames; ++$rename) {
            $page->locator('#tenant_name')->fill('Quinn ' . $rename);
            $this->testId($page, 'rename-form')->locator('button[type="submit"]')->click();
            $this->expect($this->testId($page, 'current-tenant'))->toHaveExactText('Quinn ' . $rename);
        }
        $page->goto(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, 20, static fn(PageInterface $page): bool => $page->locator('[data-test="audit-log-entries"] a[rel="next"]')->count() > 0);

        $first = self::ids($page);
        $actions = self::actions($page);
        $page->locator('[data-test="audit-log-entries"] a[rel="next"]')->click();
        $page->waitForURL('**/audit-log?cursor=*');
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(2 + $renames - 20);
        $second = self::ids($page);
        $actions = [...$actions, ...self::actions($page)];

        $all = [...$first, ...$second];
        self::assertCount(2 + $renames, $all);
        self::assertSame($all, array_values(array_unique($all)), 'no entry shows twice');
        $counts = array_count_values($actions);
        ksort($counts);
        self::assertSame(['create' => 2, 'update' => $renames], $counts);
        $this->expect($page->locator('[data-test="audit-log-entries"] a[rel="next"]'))->toHaveCount(0);
        $page->reload();
        self::assertSame($second, self::ids($page));
    }

    public function testTheTraceLinkOfAnEntryOpensItsTraceInGrafana(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Sasha Example'));
        $page->goto(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, 2);
        $link = $page->locator('[data-test="entry-resource"][data-resource-type="identity.tenant"]')->locator('xpath=ancestor::tr[1]')->locator('[data-test="entry-trace"]');
        $traceId = (string) $link->getAttribute('data-trace-id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $traceId);

        $grafana = $page->context()->waitForPopup(static function () use ($link): void {
            $link->click();
        });

        $grafana->waitForURL('https://grafana.gm.localtest.me/explore?**');
        $this->trace($grafana, $traceId);
        $this->expect($grafana->getByText('identity', ['exact' => true])->first())->toBeVisible();
        $grafana->close();
    }

    /**
     * Reloads Explore of Grafana until the trace view shows $traceId, within ARRIVAL_SECONDS: the Collector and
     * VictoriaTraces may store a trace after its audit entry.
     */
    private function trace(PageInterface $grafana, string $traceId): void
    {
        $deadline = time() + self::ARRIVAL_SECONDS;
        while (true) {
            try {
                $this->expect($grafana->getByRole('button', ['name' => $traceId, 'exact' => true]))->toBeVisible();

                return;
            } catch (AssertionException $notYet) {
                if (time() > $deadline) {
                    throw $notYet;
                }
                $grafana->reload();
            }
        }
    }

    /**
     * Reloads $page until its table shows at least $count entries and $ready holds, within ARRIVAL_SECONDS.
     *
     * @param (callable(PageInterface): bool)|null $ready
     */
    private function entries(PageInterface $page, int $count, ?callable $ready = null): void
    {
        $deadline = time() + self::ARRIVAL_SECONDS;
        while ($page->locator('[data-entry-id]')->count() < $count || (null !== $ready && !$ready($page))) {
            if (time() > $deadline) {
                self::fail(sprintf('The audit log of %s shows %d of %d entries after %d s.', $page->url(), $page->locator('[data-entry-id]')->count(), $count, self::ARRIVAL_SECONDS));
            }
            usleep(500_000);
            $page->reload();
        }
    }

    /**
     * The ids of the entries the table of $page shows, in its order.
     *
     * @return list<string>
     */
    private static function ids(PageInterface $page): array
    {
        $ids = $page->locator('[data-entry-id]')->evaluateAll('times => times.map(time => time.dataset.entryId)');
        self::assertIsArray($ids);

        return array_values(array_map(static fn(mixed $id): string => is_string($id) ? $id : '', $ids));
    }

    /**
     * The actor, the action and the resource of the rows of the entries of $resources, in the order of the table.
     *
     * @return list<list<string>>
     */
    private static function rows(PageInterface $page, string ...$resources): array
    {
        $rows = [];
        foreach ($resources as $resource) {
            $row = $page->locator(sprintf('tr:has([data-test="entry-resource"][data-resource-type="identity.%s"])', $resource));
            $rows[] = [
                trim((string) $row->locator('[data-test="entry-actor"]')->textContent()),
                trim((string) $row->locator('[data-test="entry-action"]')->textContent()),
                trim((string) $row->locator('[data-test="entry-resource"] span')->first()->textContent()),
            ];
        }

        return $rows;
    }

    /**
     * The actions of the entries the table of $page shows, in its order.
     *
     * @return list<string>
     */
    private static function actions(PageInterface $page): array
    {
        $actions = $page->locator('[data-test="entry-action"]')->evaluateAll('badges => badges.map(badge => badge.dataset.action)');
        self::assertIsArray($actions);

        return array_values(array_map(static fn(mixed $action): string => is_string($action) ? $action : '', $actions));
    }
}
