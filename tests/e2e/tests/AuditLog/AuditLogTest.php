<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\AuditLog;

use GardenManager\E2e\Accessibility;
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
    /** The entries that the creation of a tenant writes. */
    private const int OF_A_NEW_TENANT = 11;

    public function testTheAuditLogOfANewTenantShowsItsCreationThatOfItsOwnerMembershipAndDefaultRolesAndWhatTheyGrant(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Avery Example'));

        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, self::OF_A_NEW_TENANT);

        self::assertSame(
            ['identity.membership create' => 1, 'identity.role create' => 2, 'identity.tenant create' => 1, 'identity.tenant grant' => 6, 'identity.tenant update' => 1],
            self::counts($page),
            'The owner and the five permissions of the default roles are granted on the tenant, which is then activated.',
        );
        self::assertSame(
            [['service:identity', 'Created', 'Membership'], ['You', 'Created', 'Tenant'], ['service:identity', 'Created', 'Role'], ['service:identity', 'Granted', 'Tenant'], ['service:identity', 'Changed', 'Tenant']],
            self::rows($page, ['membership', 'create'], ['tenant', 'create'], ['role', 'create'], ['tenant', 'grant'], ['tenant', 'update']),
        );
        $this->expect(self::row($page, 'membership', 'create')->locator('[data-test="entry-on-behalf-of"]'))->toHaveText('for You');
        $created = self::row($page, 'tenant', 'create');
        $this->expect($created->locator('[data-test="entry-resource-id"]'))->toHaveExactText($tenant);
        self::assertSame(array_fill(0, 6, $tenant), self::row($page, 'tenant', 'grant')->locator('[data-test="entry-resource-id"]')->evaluateAll('ids => ids.map(id => id.textContent.trim())'));
        $changes = $created->locator('[data-test="entry-changes"]');
        $changes->locator('summary')->click();
        $this->expect($changes->locator('[data-test="entry-changes-table"]'))->toBeVisible();
        $value = static fn(string $field): string => trim((string) $changes->locator(sprintf('[data-test="entry-changes-table"] tr[data-field="%s"] td[data-side="after"]', $field))->textContent());
        self::assertSame(['Masked', 'provisioning'], [$value('name'), $value('status')]);
        self::assertSame([], Accessibility::violations($page));
    }

    public function testAFilterChangesTheUrlAndTheRowsAndAReloadShowsTheSameView(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Morgan Example'));
        $page->goto(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->entries($page, self::OF_A_NEW_TENANT);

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
        $page->waitForURL('**/audit-log?actor=service*resourceType=identity.membership');
        self::assertSame($filtered, self::ids($page));
        $this->testId($page, 'audit-log-clear')->click();
        $page->waitForURL(Environment::app('/t/' . $tenant . '/audit-log'));
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(self::OF_A_NEW_TENANT);
    }

    public function testTheReadOfTheMembersShowsOnDemandWithWhatWasRead(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $page->goto(Environment::app('/t/' . $tenant . '/members'));
        $log = Environment::app('/t/' . $tenant . '/audit-log');

        $page->goto($log . '?resourceType=identity.user&action=sensitive-read');
        $this->entries($page, 1);
        $page->goto($log);
        $this->entries($page, self::OF_A_NEW_TENANT);
        $page->locator('#kind')->selectOption('read');
        $this->testId($page, 'audit-log-filter')->click();
        $page->waitForURL($log . '?kind=read');

        $read = self::row($page, 'user', 'sensitive-read')->first();
        $this->expect($read->locator('[data-test="entry-actor"]'))->toHaveExactText('You');
        $this->expect($read->locator('[data-test="entry-resource-id"]'))->toHaveCount(0);
        $read->locator('[data-test="entry-changes"] summary')->click();
        $this->expect($read->locator('tr[data-field="count"] td'))->toHaveExactText('1');
        self::assertSame([], Accessibility::violations($page));
    }

    public function testPagingForwardShowsEveryEntryOnce(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Quinn Example'));
        $page->goto(Environment::app('/t/' . $tenant . '/settings'));
        $renames = 12;
        for ($rename = 1; $rename <= $renames; ++$rename) {
            $page->locator('#tenant_name')->fill('Quinn ' . $rename);
            $this->testId($page, 'rename-form')->locator('button[type="submit"]')->click();
            $this->expect($this->testId($page, 'current-tenant'))->toHaveExactText('Quinn ' . $rename);
        }
        $log = Environment::app('/t/' . $tenant . '/audit-log');
        $expected = ['create' => 4, 'grant' => 6, 'update' => $renames + 1];
        foreach ($expected as $action => $count) {
            $page->goto($log . '?action=' . $action);
            $this->entries($page, $count);
        }

        $page->goto($log);
        $first = self::ids($page);
        $actions = self::actions($page);
        $page->locator('[data-test="audit-log-entries"] a[rel="next"]')->click();
        $page->waitForURL('**/audit-log?cursor=*');
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount(self::OF_A_NEW_TENANT + $renames - 20);
        $second = self::ids($page);
        $actions = [...$actions, ...self::actions($page)];

        $all = [...$first, ...$second];
        self::assertCount(self::OF_A_NEW_TENANT + $renames, $all);
        self::assertSame($all, array_values(array_unique($all)), 'no entry shows twice');
        $counts = array_count_values($actions);
        ksort($counts);
        self::assertSame($expected, $counts);
        $this->expect($page->locator('[data-test="audit-log-entries"] a[rel="next"]'))->toHaveCount(0);
        $page->reload();
        self::assertSame($second, self::ids($page));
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
     * The actor, the action and the resource of the first row of the entries of each resource and action, in the order
     * given.
     *
     * @param array{string, string} ...$entries the resource of identity and the action of each entry
     *
     * @return list<list<string>>
     */
    private static function rows(PageInterface $page, array ...$entries): array
    {
        $rows = [];
        foreach ($entries as [$resource, $action]) {
            $row = self::row($page, $resource, $action)->first();
            $rows[] = [
                trim((string) $row->locator('[data-test="entry-actor"]')->textContent()),
                trim((string) $row->locator('[data-test="entry-action"]')->textContent()),
                trim((string) $row->locator('[data-test="entry-resource"] span')->first()->textContent()),
            ];
        }

        return $rows;
    }

    /**
     * The rows of the entries of a resource of identity with the action.
     */
    private static function row(PageInterface $page, string $resource, string $action): LocatorInterface
    {
        return $page->locator(sprintf('tr:has([data-test="entry-resource"][data-resource-type="identity.%s"]):has([data-test="entry-action"][data-action="%s"])', $resource, $action));
    }

    /**
     * How many entries of each resource type and action the table of $page shows, by both, sorted.
     *
     * @return array<string, int>
     */
    private static function counts(PageInterface $page): array
    {
        $entries = $page->locator('tr:has([data-entry-id])')->evaluateAll('rows => rows.map(row => row.querySelector(\'[data-test="entry-resource"]\').dataset.resourceType + " " + row.querySelector(\'[data-test="entry-action"]\').dataset.action)');
        self::assertIsArray($entries);
        $counts = array_count_values(array_map(static fn(mixed $entry): string => is_string($entry) ? $entry : '', $entries));
        ksort($counts);

        return $counts;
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
