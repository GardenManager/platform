<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\AuditLog;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;

/**
 * The audit log of a tenant in web, which reads the changes and the permission changes that identity made through its
 * outbox, Kafka and the consumer of audit. The vertical slice test follows the trace link of an entry.
 */
final class AuditLogTest extends TenancyTestCase
{
    public function testTheAuditLogOfANewTenantShowsTheCreationOfTheTenantAndOfItsOwnerMembershipAndTheGrantOfItsOwner(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Avery Example'));

        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, 3);

        self::assertSame(
            [['You', 'Created', 'Membership'], ['You', 'Created', 'Tenant'], ['You', 'Granted', 'Tenant']],
            self::rows($page, ['membership', 'create'], ['tenant', 'create'], ['tenant', 'grant']),
        );
        $created = self::row($page, 'tenant', 'create');
        $this->expect($created->locator('[data-test="entry-resource-id"]'))->toHaveExactText($tenant);
        $this->expect(self::row($page, 'tenant', 'grant')->locator('[data-test="entry-resource-id"]'))->toHaveExactText($tenant);
        $changes = $created->locator('[data-test="entry-changes"]');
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
        $this->entries($page, 3);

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
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(3);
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
        $log = Environment::app('/t/' . $tenant . '/audit-log');
        $this->everyEntry($page, $log, 3 + $renames);

        $page->goto($log);
        $first = self::ids($page);
        $actions = self::actions($page);
        $page->locator('[data-test="audit-log-entries"] a[rel="next"]')->click();
        $page->waitForURL('**/audit-log?cursor=*');
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(3 + $renames - 20);
        $second = self::ids($page);
        $actions = [...$actions, ...self::actions($page)];

        $all = [...$first, ...$second];
        self::assertCount(3 + $renames, $all);
        self::assertSame($all, array_values(array_unique($all)), 'no entry shows twice');
        $counts = array_count_values($actions);
        ksort($counts);
        self::assertSame(['create' => 2, 'grant' => 1, 'update' => $renames], $counts);
        $this->expect($page->locator('[data-test="audit-log-entries"] a[rel="next"]'))->toHaveCount(0);
        $page->reload();
        self::assertSame($second, self::ids($page));
    }

    /**
     * Reloads $page until its table shows at least $count entries, within the arrival bound.
     */
    private function entries(PageInterface $page, int $count): void
    {
        $attempt = 0;
        Arrival::await(
            static function () use ($page, $count, &$attempt): ?true {
                if ($attempt++ > 0) {
                    $page->reload();
                }

                return $page->locator('[data-entry-id]')->count() >= $count ? true : null;
            },
            static fn(int $seconds): string => sprintf('The audit log of %s shows %d of %d entries after %d s.', $page->url(), $page->locator('[data-entry-id]')->count(), $count, $seconds),
        );
    }

    /**
     * Opens the audit log at $log and follows its next links until its pages show at least $count entries in all,
     * from its first page again at every attempt, within the arrival bound.
     */
    private function everyEntry(PageInterface $page, string $log, int $count): void
    {
        $shown = 0;
        Arrival::await(
            static function () use ($page, $log, $count, &$shown): ?true {
                $page->goto($log);
                $shown = $page->locator('[data-entry-id]')->count();
                $next = $page->locator('[data-test="audit-log-entries"] a[rel="next"]');
                while ($next->count() > 0) {
                    $href = $next->evaluate('link => link.href');
                    self::assertIsString($href);
                    $page->goto($href);
                    $shown += $page->locator('[data-entry-id]')->count();
                }

                return $shown >= $count ? true : null;
            },
            static fn(int $seconds): string => sprintf('The pages of the audit log %s show %d of %d entries after %d s.', $log, $shown, $count, $seconds),
        );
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
     * The actor, the action and the resource of the rows of the entries of each resource and action, in the order given.
     *
     * @param array{string, string} ...$entries the resource of identity and the action of each entry
     *
     * @return list<list<string>>
     */
    private static function rows(PageInterface $page, array ...$entries): array
    {
        $rows = [];
        foreach ($entries as [$resource, $action]) {
            $row = self::row($page, $resource, $action);
            $rows[] = [
                trim((string) $row->locator('[data-test="entry-actor"]')->textContent()),
                trim((string) $row->locator('[data-test="entry-action"]')->textContent()),
                trim((string) $row->locator('[data-test="entry-resource"] span')->first()->textContent()),
            ];
        }

        return $rows;
    }

    /**
     * The row of the entry of a resource of identity with the action.
     */
    private static function row(PageInterface $page, string $resource, string $action): LocatorInterface
    {
        return $page->locator(sprintf('tr:has([data-test="entry-resource"][data-resource-type="identity.%s"]):has([data-test="entry-action"][data-action="%s"])', $resource, $action));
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
