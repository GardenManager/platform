<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\AuditLog\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\AuditLog\Infrastructure\Form\AuditLogFilterType;
use GardenManager\Web\AuditLog\Infrastructure\Http\AuditLogController;
use GardenManager\Web\AuditLog\Infrastructure\Http\HttpAuditLogApi;
use GardenManager\Web\AuditLog\Infrastructure\Navigation\AuditLogNavigation;
use GardenManager\Web\AuditLog\Infrastructure\Table\AuditEntriesTable;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubAuditApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The audit log page of a tenant over the audit log API of audit: the entries, the filters of the query, the pages and
 * how a failure of the API shows.
 */
#[CoversClass(AuditLogController::class)]
#[CoversClass(AuditEntriesTable::class)]
#[CoversClass(AuditLogFilterType::class)]
#[CoversClass(AuditLogNavigation::class)]
#[CoversClass(HttpAuditLogApi::class)]
final class AuditLogControllerTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string ALICE = 'user:' . self::PRINCIPAL_ID;
    private const string BOB = 'user:6b0d3c4e-1f2a-5b3c-9d4e-5f6a7b8c9d0e';
    private const string TENANT = StubIdentityApi::TENANT_ID;
    private const string MEMBERSHIP = '01JF3Q7X8Y9Z0A1B2C3D4E5FCP';
    private const string OTHER_TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5FDQ';
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PAGE = self::APP . '/t/' . self::TENANT . '/audit-log';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubAuditApi::start();
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testTheLogShowsTheEntriesOfTheTenantNewestFirstWithWhoDidWhatToWhichResourceAndTheTrace(): void
    {
        $tenant = StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T09:00:00Z', 'traceId' => self::TRACE]);
        $membership = StubAuditApi::add(self::TENANT, [
            'occurredAt' => '2026-12-16T09:00:00Z',
            'resourceType' => 'identity.membership',
            'resourceId' => Ulid::fromString(self::MEMBERSHIP)->toRfc4122(),
            'after' => ['role' => 'owner', 'user' => self::PRINCIPAL_ID],
            'traceId' => self::TRACE,
        ]);
        $suspension = StubAuditApi::add(self::TENANT, [
            'occurredAt' => '2026-12-16T10:15:42Z',
            'actor' => 'service:identity',
            'onBehalfOf' => self::BOB,
            'action' => 'update',
            'before' => ['name' => '[masked]', 'status' => 'active'],
            'after' => ['name' => '[masked]', 'status' => 'suspended'],
        ]);

        $page = $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame('Audit log', $page->filter('main h1')->text());
        self::assertSame(
            [['GET', StubAuditApi::entriesUrl(self::TENANT), ['kind' => 'change', 'limit' => '20']]],
            array_map(static fn(array $request): array => [$request['method'], $request['path'], $request['query']], StubAuditApi::requests()),
            'the page and its table read the page once',
        );
        $table = $page->filter('[data-test="audit-log-entries"]');
        self::assertSame('Audit log entries', $table->filter('table caption')->text());
        self::assertSame(['Time (UTC)', 'Actor', 'Action', 'Resource', 'Changes', 'Actions'], $table->filter('[data-slot="table-header"] th')->each(static fn(Crawler $head): string => $head->text()));
        self::assertSame([$suspension['id'], $membership['id'], $tenant['id']], self::ids($page), 'newest first, then by id within a second');
        self::assertSame(
            [
                ['2026-12-16 10:15:42', 'service:identity for user:6b0d3c4e-1f2a-5b3c-9d4e-5f6a7b8c9d0e', 'Changed', 'Tenant ' . self::TENANT],
                ['2026-12-16 09:00:00', 'You', 'Created', 'Membership ' . self::MEMBERSHIP],
                ['2026-12-16 09:00:00', 'You', 'Created', 'Tenant ' . self::TENANT],
            ],
            $table->filter('tbody tr[data-slot="table-row"]')->each(static fn(Crawler $row): array => array_slice($row->children('td')->each(static fn(Crawler $cell): string => $cell->text()), 0, 4)),
        );
        self::assertSame('2026-12-16T10:15:42Z', $table->filter('[data-test="entry-time"]')->first()->attr('datetime'));

        $created = $table->filter('tbody tr[data-slot="table-row"]')->eq(2);
        self::assertSame('/t/' . self::TENANT . '/audit-log?actor=' . self::ALICE, $created->filter('[data-test="entry-actor"]')->attr('href'));
        self::assertSame('/t/' . self::TENANT . '/audit-log?resourceType=identity.tenant&resourceId=' . self::TENANT, $created->filter('[data-test="entry-resource"]')->attr('href'));
        self::assertSame('2 fields', $created->filter('[data-test="entry-changes"] summary')->text());
        self::assertSame(
            [['name', 'Not set', 'Masked'], ['status', 'Not set', 'active']],
            $created->filter('[data-test="entry-changes-table"] tbody tr')->each(static fn(Crawler $row): array => $row->filter('th, td')->each(static fn(Crawler $cell): string => $cell->text())),
        );
        self::assertSame(
            [['name', 'Masked', 'Masked'], ['status', 'active', 'suspended']],
            $table->filter('tbody tr[data-slot="table-row"]')->eq(0)->filter('[data-test="entry-changes-table"] tbody tr')->each(static fn(Crawler $row): array => $row->filter('th, td')->each(static fn(Crawler $cell): string => $cell->text())),
        );

        $trace = $created->filter('[data-test="entry-trace"]');
        self::assertSame(self::TRACE, $trace->attr('data-trace-id'));
        self::assertSame('_blank', $trace->attr('target'));
        $url = (string) $trace->attr('href');
        self::assertStringStartsWith('https://grafana.test/explore?', $url);
        self::assertStringContainsString(self::TRACE, urldecode($url));

        self::assertSame('page', $page->filter('[data-test="navigation"] a[href="/t/' . self::TENANT . '/audit-log"]')->attr('aria-current'));
        self::assertSame(
            [['North plots', '/t/' . self::TENANT], ['Audit log', null]],
            $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]')->each(static fn(Crawler $item): array => [trim($item->text()), $item->filter('a')->count() > 0 ? $item->filter('a')->attr('href') : null]),
        );
        self::assertCount(0, $page->filter('[data-test="audit-log-clear"]'));
    }

    public function testTheSidebarOfEveryTenantPageLeadsToTheAuditLogOfItsTenant(): void
    {
        $page = $this->browser->request('GET', self::APP . '/t/' . self::TENANT);

        self::assertSame('Audit log', $page->filter('[data-test="navigation"] a[href="/t/' . self::TENANT . '/audit-log"]')->text());
        self::assertCount(0, $this->browser->request('GET', self::APP . '/')->filter('[data-test="navigation"] a[href$="/audit-log"]'));
    }

    public function testTheFiltersOfTheQueryReachAuditAndTheFormAndTheTable(): void
    {
        StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T09:00:00Z']);
        $kept = StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T11:00:00Z', 'action' => 'update', 'before' => ['status' => 'active'], 'after' => ['status' => 'suspended']]);
        StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T12:00:00Z', 'action' => 'update', 'resourceType' => 'identity.membership', 'before' => ['role' => 'owner'], 'after' => ['role' => 'member']]);

        $page = $this->browser->request('GET', self::PAGE . '?action=update&resourceType=identity.tenant&from=2026-12-16T10:00:00');

        self::assertResponseIsSuccessful();
        self::assertSame([['action' => 'update', 'resourceType' => 'identity.tenant', 'from' => '2026-12-16T10:00:00Z', 'limit' => '20']], array_column(StubAuditApi::requests(), 'query'));
        self::assertSame([$kept['id']], self::ids($page));
        $form = $page->filter('form[data-test="audit-log-filters"]');
        self::assertSame('GET', strtoupper((string) $form->attr('method')));
        self::assertSame('/t/' . self::TENANT . '/audit-log', $form->attr('action'));
        self::assertSame('update', $form->filter('select#action option[selected]')->attr('value'));
        self::assertSame('identity.tenant', $form->filter('input#resourceType')->attr('value'));
        self::assertSame('2026-12-16T10:00:00', $form->filter('input#from')->attr('value'));
        self::assertSame('datetime-local', $form->filter('input#from')->attr('type'));
        self::assertSame('/t/' . self::TENANT . '/audit-log', $page->filter('[data-test="audit-log-clear"]')->attr('href'));
        self::assertSame(
            '/t/' . self::TENANT . '/audit-log?actor=' . self::ALICE . '&action=update&resourceType=identity.tenant&from=2026-12-16T10:00:00',
            $page->filter('[data-test="entry-actor"]')->attr('href'),
            'a click on an actor keeps the other filters',
        );
    }

    public function testADeniedRequestAGrantAndARevocationShowWithTheirActionsAndDetailsAndTheFilterTakesTheirActions(): void
    {
        StubAuditApi::add(self::TENANT, [
            'occurredAt' => '2026-12-16T11:00:00Z',
            'actor' => self::BOB,
            'action' => 'access-denied',
            'after' => ['deniedBy' => 'permission', 'permission' => 'can_manage_tenant', 'route' => 'rename_tenant'],
        ]);
        StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T10:00:00Z', 'action' => 'grant', 'after' => ['relation' => 'owner', 'subject' => self::BOB]]);
        StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T09:00:00Z', 'action' => 'revoke', 'before' => ['relation' => 'owner', 'subject' => self::BOB], 'after' => null]);

        $page = $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $rows = $page->filter('[data-test="audit-log-entries"] tbody tr[data-slot="table-row"]');
        self::assertSame(
            [
                ['2026-12-16 11:00:00', self::BOB, 'Access denied', 'Tenant ' . self::TENANT],
                ['2026-12-16 10:00:00', 'You', 'Granted', 'Tenant ' . self::TENANT],
                ['2026-12-16 09:00:00', 'You', 'Revoked', 'Tenant ' . self::TENANT],
            ],
            $rows->each(static fn(Crawler $row): array => array_slice($row->children('td')->each(static fn(Crawler $cell): string => $cell->text()), 0, 4)),
        );
        self::assertSame(['access-denied', 'grant', 'revoke'], $rows->filter('[data-test="entry-action"]')->each(static fn(Crawler $action): ?string => $action->attr('data-action')));
        $changes = static fn(int $row): array => $rows->eq($row)->filter('[data-test="entry-changes-table"] tbody tr')->each(static fn(Crawler $field): array => $field->filter('th, td')->each(static fn(Crawler $cell): string => $cell->text()));
        self::assertSame([['deniedBy', 'Not set', 'permission'], ['permission', 'Not set', 'can_manage_tenant'], ['route', 'Not set', 'rename_tenant']], $changes(0));
        self::assertSame([['relation', 'Not set', 'owner'], ['subject', 'Not set', self::BOB]], $changes(1));
        self::assertSame([['relation', 'owner', 'Not set'], ['subject', self::BOB, 'Not set']], $changes(2));
        self::assertSame(
            [['', 'Any action'], ['create', 'Created'], ['update', 'Changed'], ['delete', 'Deleted'], ['access-denied', 'Access denied'], ['grant', 'Granted'], ['revoke', 'Revoked'], ['sensitive-read', 'Read (sensitive)'], ['read', 'Read'], ['tenant-switch', 'Switched to this tenant']],
            $page->filter('select#action option')->each(static fn(Crawler $option): array => [(string) $option->attr('value'), $option->text()]),
        );

        foreach (['access-denied', 'grant', 'revoke'] as $action) {
            StubAuditApi::start();
            $filtered = $this->browser->request('GET', self::PAGE . '?action=' . $action);

            self::assertResponseIsSuccessful();
            self::assertSame([['action' => $action, 'limit' => '20']], array_column(StubAuditApi::requests(), 'query'), $action);
            self::assertSame($action, $filtered->filter('select#action option[selected]')->attr('value'), $action);
        }
    }

    public function testTheReadsShowOnDemandWithWhatWasReadAndAListNamesNoResource(): void
    {
        $change = StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T12:00:00Z']);
        $list = StubAuditApi::add(self::TENANT, [
            'occurredAt' => '2026-12-16T11:00:00Z',
            'action' => 'sensitive-read',
            'resourceType' => 'identity.user',
            'resourceId' => null,
            'after' => ['route' => 'members', 'filter' => ['search' => '[masked]'], 'count' => 2, 'ids' => [self::PRINCIPAL_ID, '6b0d3c4e-1f2a-5b3c-9d4e-5f6a7b8c9d0e']],
        ]);
        $tenant = StubAuditApi::add(self::TENANT, [
            'occurredAt' => '2026-12-16T10:00:00Z',
            'action' => 'read',
            'after' => ['route' => 'tenant', 'count' => 1, 'ids' => [Ulid::fromString(self::TENANT)->toRfc4122()]],
        ]);

        self::assertSame([$change['id']], self::ids($this->browser->request('GET', self::PAGE)), 'The page shows the changes unless it is asked for more.');
        self::assertSame([$change['id'], $list['id'], $tenant['id']], self::ids($this->browser->request('GET', self::PAGE . '?kind=all')));
        self::assertSame([$tenant['id']], self::ids($this->browser->request('GET', self::PAGE . '?action=read')));

        $page = $this->browser->request('GET', self::PAGE . '?kind=read');

        self::assertResponseIsSuccessful();
        self::assertSame([$list['id'], $tenant['id']], self::ids($page));
        self::assertSame(
            [['', 'Changes and denied requests', false], ['read', 'Reads', true], ['authentication', 'Switches to this tenant', false], ['all', 'Everything', false]],
            $page->filter('select#kind option')->each(static fn(Crawler $option): array => [(string) $option->attr('value'), $option->text(), null !== $option->attr('selected')]),
        );
        $rows = $page->filter('[data-test="audit-log-entries"] tbody tr[data-slot="table-row"]');
        self::assertSame(
            [['Read (sensitive)', 'User'], ['Read', 'Tenant ' . self::TENANT]],
            $rows->each(static fn(Crawler $row): array => array_slice($row->children('td')->each(static fn(Crawler $cell): string => $cell->text()), 2, 2)),
        );
        self::assertSame('/t/' . self::TENANT . '/audit-log?kind=read&resourceType=identity.user', $rows->eq(0)->filter('[data-test="entry-resource"]')->attr('href'));
        self::assertSame(['2 items read', '1 item read'], $page->filter('[data-test="entry-changes"] summary')->each(static fn(Crawler $summary): string => $summary->text()));
        self::assertSame(['Field', 'Value'], $rows->eq(0)->filter('[data-test="entry-changes-table"] thead th')->each(static fn(Crawler $head): string => $head->text()));
        self::assertSame(
            [['route', 'members'], ['filter', '{"search":"[masked]"}'], ['count', '2'], ['ids', '["' . self::PRINCIPAL_ID . '","6b0d3c4e-1f2a-5b3c-9d4e-5f6a7b8c9d0e"]']],
            $rows->eq(0)->filter('[data-test="entry-changes-table"] tbody tr')->each(static fn(Crawler $field): array => $field->filter('th, td')->each(static fn(Crawler $cell): string => $cell->text())),
        );
    }

    public function testASwitchToTheTenantShowsOnDemandOnly(): void
    {
        $change = StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T12:00:00Z']);
        $switch = StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T11:00:00Z', 'action' => 'tenant-switch', 'after' => null]);

        self::assertSame([$change['id']], self::ids($this->browser->request('GET', self::PAGE)));
        self::assertSame([$change['id'], $switch['id']], self::ids($this->browser->request('GET', self::PAGE . '?kind=all')));
        self::assertSame([$switch['id']], self::ids($this->browser->request('GET', self::PAGE . '?kind=authentication')));

        $page = $this->browser->request('GET', self::PAGE . '?action=tenant-switch');

        self::assertSame([$switch['id']], self::ids($page));
        self::assertSame('tenant-switch', $page->filter('select#action option[selected]')->attr('value'));
        self::assertSame(
            [['2026-12-16 11:00:00', 'You', 'Switched to this tenant', 'Tenant ' . self::TENANT, 'No fields']],
            $page->filter('[data-test="audit-log-entries"] tbody tr[data-slot="table-row"]')->each(static fn(Crawler $row): array => array_slice($row->children('td')->each(static fn(Crawler $cell): string => $cell->text()), 0, 5)),
        );
    }

    public function testAUserThatWasReadShowsByThePrincipalId(): void
    {
        StubAuditApi::add(self::TENANT, ['action' => 'sensitive-read', 'resourceType' => 'identity.user', 'resourceId' => self::PRINCIPAL_ID, 'after' => ['route' => 'member', 'count' => 1, 'ids' => [self::PRINCIPAL_ID]]]);

        $resource = $this->browser->request('GET', self::PAGE . '?kind=read')->filter('[data-test="entry-resource"]');

        self::assertSame(self::PRINCIPAL_ID, $resource->filter('[data-test="entry-resource-id"]')->text());
        self::assertSame('/t/' . self::TENANT . '/audit-log?kind=read&resourceType=identity.user&resourceId=' . self::PRINCIPAL_ID, $resource->attr('href'));
    }

    public function testSubmittingTheFormChangesTheUrlAndTheRowsAndAReloadOfThatUrlShowsTheSameView(): void
    {
        StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T09:00:00Z']);
        $bobs = StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T09:30:00Z', 'actor' => self::BOB, 'action' => 'update', 'before' => ['status' => 'active'], 'after' => ['status' => 'suspended']]);
        $form = $this->browser->request('GET', self::PAGE)->filter('form[data-test="audit-log-filters"]')->form();

        $page = $this->browser->submit($form, ['actor' => self::BOB]);

        self::assertResponseIsSuccessful();
        $url = $this->browser->getRequest()->getUri();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(self::BOB, $query['actor'] ?? null);
        self::assertSame([$bobs['id']], self::ids($page));
        self::assertSame(['kind' => 'change', 'actor' => self::BOB, 'limit' => '20'], array_column(StubAuditApi::requests(), 'query')[1] ?? null);

        $again = $this->browser->request('GET', $url);

        self::assertSame(self::ids($page), self::ids($again));
        self::assertSame(self::BOB, $again->filter('input#actor')->attr('value'));
    }

    public function testFollowingTheNextLinksListsEveryEntryOnceAndAReloadShowsTheSamePage(): void
    {
        $all = self::entries(47);
        $ids = [];
        $page = $this->browser->request('GET', self::PAGE . '?action=create');
        $pages = 1;
        while (true) {
            $ids = [...$ids, ...self::ids($page)];
            $next = $page->filter('[data-test="audit-log-entries"] a[rel="next"]');
            if (0 === $next->count()) {
                break;
            }
            self::assertStringContainsString('action=create', (string) $next->attr('href'), 'the next page keeps the filters');
            $page = $this->browser->click($next->link());
            ++$pages;
        }

        self::assertSame(3, $pages);
        self::assertSame($all, $ids);
        $last = self::ids($page);
        self::assertSame($last, self::ids($this->browser->request('GET', $this->browser->getRequest()->getUri())));
        foreach (StubAuditApi::requests() as $request) {
            self::assertSame('create', $request['query']['action'] ?? null);
        }
    }

    public function testTheLiveTableAsksForTheNextPageWithTheTenantAndTheFiltersOfThePage(): void
    {
        self::entries(25);
        $table = $this->createLiveComponent('DesignSystem:DataTable', [
            'source' => 'audit_log.entries',
            'parameters' => ['tenant' => self::TENANT, 'action' => 'create', 'from' => '2026-12-16T09:00:00'],
        ], $this->browser);
        $first = $table->render()->crawler();
        $next = (string) $first->filter('a[rel="next"]')->attr('data-live-cursor-param');

        $second = $table->call('goTo', ['cursor' => $next])->render()->crawler();

        self::assertSame([20, 5], [$first->filter('tbody tr')->count(), $second->filter('tbody tr')->count()]);
        self::assertSame(
            [
                ['action' => 'create', 'from' => '2026-12-16T09:00:00Z', 'limit' => '20'],
                ['action' => 'create', 'from' => '2026-12-16T09:00:00Z', 'limit' => '20', 'cursor' => $next],
            ],
            array_column(StubAuditApi::requests(), 'query'),
        );
        self::assertSame([StubAuditApi::entriesUrl(self::TENANT)], array_values(array_unique(array_column(StubAuditApi::requests(), 'path'))));
        self::assertCount(0, $second->filter('a[rel="next"]'));
    }

    public function testARerenderCannotTakeTheTableToAnotherTenantOrOtherFilters(): void
    {
        $table = $this->createLiveComponent('DesignSystem:DataTable', [
            'source' => 'audit_log.entries',
            'parameters' => ['tenant' => self::TENANT, 'action' => 'create'],
        ], $this->browser);
        $props = json_decode((string) $table->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        $router = self::getContainer()->get(UrlGeneratorInterface::class);
        self::assertInstanceOf(UrlGeneratorInterface::class, $router);
        $live = $router->generate('ux_live_component', ['_live_component' => 'DesignSystem:DataTable']);
        $tampered = [
            'an update of the parameters' => ['props' => $props, 'updated' => ['parameters' => ['tenant' => self::OTHER_TENANT]]],
            'an update of one parameter' => ['props' => $props, 'updated' => ['parameters.tenant' => self::OTHER_TENANT]],
            'other parameters under the checksum of the page' => ['props' => [...$props, 'parameters' => ['tenant' => self::OTHER_TENANT]]],
            'a filter dropped under the checksum of the page' => ['props' => [...$props, 'parameters' => ['tenant' => self::TENANT]]],
        ];
        // TestLiveComponent lets exceptions through the browser.
        $this->browser->catchExceptions(true);

        foreach ($tampered as $case => $data) {
            StubAuditApi::start();
            $this->browser->request('POST', self::APP . $live, ['data' => json_encode($data, JSON_THROW_ON_ERROR)]);

            $status = $this->browser->getResponse()->getStatusCode();
            self::assertGreaterThanOrEqual(400, $status, $case);
            self::assertLessThan(500, $status, $case);
            self::assertSame([], StubAuditApi::requests(), $case);
        }
    }

    public function testAnEmptyLogShowsTheEmptyState(): void
    {
        $page = $this->browser->request('GET', self::PAGE . '?actor=' . rawurlencode(self::BOB));

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-test="audit-log-entries"] table'));
        self::assertSame('No entries', $page->filter('[data-test="audit-log-entries"] [data-slot="empty-title"]')->text());
    }

    public function testAFilterThatAuditRefusesShowsAtItsFieldAndTheEntriesAsNotListed(): void
    {
        $page = $this->browser->request('GET', self::PAGE . '?actor=alice');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This value is not a principal.', $page->filter('#actor_error')->text());
        self::assertSame('true', $page->filter('input#actor')->attr('aria-invalid'));
        self::assertSame('alice', $page->filter('input#actor')->attr('value'));
        self::assertCount(0, $page->filter('[data-test="audit-log-entries"]'));
        $failed = $page->filter('[data-test="audit-log-failed"]');
        self::assertSame('The entries could not be listed', $failed->filter('[data-slot="empty-title"]')->text());
        self::assertSame('/t/' . self::TENANT . '/audit-log', $failed->filter('[data-test="audit-log-reset"]')->attr('href'));
    }

    public function testAnEndThatIsNotAfterTheStartShowsAtTheEnd(): void
    {
        $page = $this->browser->request('GET', self::PAGE . '?from=2026-12-16T10:00:00&to=2026-12-16T09:00:00');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This value should be after from.', $page->filter('#to_error')->text());
    }

    public function testATimeTheFormCannotReadShowsAtItsFieldWithoutCallingAudit(): void
    {
        $page = $this->browser->request('GET', self::PAGE . '?from=yesterday');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('Enter a valid date.', $page->filter('#from_error')->text());
        self::assertSame([], StubAuditApi::requests());
        self::assertCount(1, $page->filter('[data-test="audit-log-failed"]'));
        self::assertSame(['Clear filters', '/t/' . self::TENANT . '/audit-log'], [$page->filter('[data-test="audit-log-reset"]')->text(), $page->filter('[data-test="audit-log-reset"]')->attr('href')]);
        self::assertSame('/t/' . self::TENANT . '/audit-log', $page->filter('[data-test="audit-log-clear"]')->attr('href'));
    }

    public function testACursorThatAuditDidNotGiveIsAnErrorToastOverTheEntriesNotListed(): void
    {
        StubAuditApi::add(self::TENANT);

        $page = $this->browser->request('GET', self::PAGE . '?cursor=forged');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['error', 'This could not be done. Please try again.']], FlashToasts::typesAndTitles($page));
        self::assertCount(1, $page->filter('[data-test="audit-log-failed"]'));
        self::assertSame(['Show the newest entries', '/t/' . self::TENANT . '/audit-log'], [$page->filter('[data-test="audit-log-reset"]')->text(), $page->filter('[data-test="audit-log-reset"]')->attr('href')]);
        self::assertCount(0, $page->filter('[data-test="audit-log-clear"]'));
    }

    public function testAUserWithoutThePermissionSeesNoEntryAndGetsTheForbiddenPageOfTheShellAtItsUrl(): void
    {
        StubIdentityApi::permissions(['can_view_tenant']);
        StubAuditApi::answer(self::TENANT, StubAuditApi::problem(403, ['type' => 'permission-denied', 'title' => 'Permission denied', 'status' => 403, 'detail' => 'can_view_audit_log']));

        self::assertCount(0, $this->browser->request('GET', self::APP . '/t/' . self::TENANT)->filter('[data-test="navigation"] a[href$="/audit-log"]'));
        $page = $this->browser->request('GET', self::PAGE);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $error = $page->filter('[data-test="shell-main"] [data-test="error-page"]');
        self::assertSame('403', $error->attr('data-status'));
        self::assertSame('Access denied', $error->filter('[data-test="error-title"]')->text());
        self::assertSame('You do not have permission to see this.', $error->filter('[data-test="error-message"]')->text());
        self::assertCount(0, $page->filter('[data-test="audit-log-entries"]'));
        self::assertStringNotContainsString('can_view_audit_log', (string) $this->browser->getResponse()->getContent());
        self::assertCount(0, $page->filter('[data-test="navigation"] a[href$="/audit-log"]'));
    }

    /**
     * @return iterable<string, array{MockResponse, int}>
     */
    public static function failures(): iterable
    {
        yield 'an error of audit' => [StubAuditApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]), Response::HTTP_BAD_GATEWAY];
        yield 'no problem document' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502, 'response_headers' => ['Content-Type' => 'text/html']]), Response::HTTP_BAD_GATEWAY];
        yield 'an entry that is none' => [new MockResponse('{"items": [{"id": "x"}], "next": null, "previous": null}', ['response_headers' => ['Content-Type' => 'application/json']]), Response::HTTP_BAD_GATEWAY];
        yield 'audit not reached' => [new MockResponse('', ['error' => 'Could not resolve host: api.test']), Response::HTTP_SERVICE_UNAVAILABLE];
    }

    #[DataProvider('failures')]
    public function testAFailureOfAuditIsTheErrorPageOfTheShellWithoutAStackTrace(MockResponse $answer, int $status): void
    {
        StubAuditApi::answer(self::TENANT, $answer);

        $page = $this->browser->request('GET', self::PAGE);

        self::assertResponseStatusCodeSame($status);
        $error = $page->filter('[data-test="shell-main"] [data-test="error-page"]');
        self::assertSame('Something went wrong', $error->filter('[data-test="error-title"]')->text());
        self::assertSame('Your request could not be completed. Please try again in a moment.', $error->filter('[data-test="error-message"]')->text());
        self::assertStringNotContainsString('api.test', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('Stack trace', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * Adds $count creations, a few in one second, and returns their ids newest first.
     *
     * @return list<string>
     */
    private static function entries(int $count): array
    {
        $ids = [];
        for ($index = 0; $index < $count; ++$index) {
            $ids[] = StubAuditApi::add(self::TENANT, ['occurredAt' => sprintf('2026-12-16T09:%02d:00Z', intdiv($index, 3))])['id'];
        }
        StubAuditApi::add(self::TENANT, ['occurredAt' => '2026-12-16T09:59:59Z', 'action' => 'delete', 'before' => ['role' => 'owner'], 'after' => null]);

        return array_reverse($ids);
    }

    /**
     * The ids of the entries of the table of a page.
     *
     * @return list<string>
     */
    private static function ids(Crawler $page): array
    {
        return $page->filter('[data-entry-id]')->each(static fn(Crawler $row): string => (string) $row->attr('data-entry-id'));
    }
}
