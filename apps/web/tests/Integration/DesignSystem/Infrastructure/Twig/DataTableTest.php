<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Twig;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoDataTable;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoPlants;
use GardenManager\Web\DesignSystem\Infrastructure\Twig\CursorTable;
use GardenManager\Web\DesignSystem\Infrastructure\Twig\DataTable;
use GardenManager\Web\Tests\Fixture\RecordingDemoApi;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * DesignSystem:DataTable over the demo list API: the demo component, which answers without login under /_components,
 * and the component of the app, which answers under /_live after a login.
 */
#[CoversClass(CursorTable::class)]
#[CoversClass(DataTable::class)]
#[CoversClass(DemoDataTable::class)]
#[CoversClass(DemoPlants::class)]
#[CoversClass(Sort::class)]
final class DataTableTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use SignsIn;

    private const string COMPONENTS = self::APP . '/_components';
    private const array FIRST_PAGE = ['Basil', 'Beetroot', 'Borage', 'Carrot', 'Chard'];
    private const array SECOND_PAGE = ['Chives', 'Courgette', 'Cucumber', 'Dill', 'Fennel'];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        RecordingDemoApi::start();
        CapturedLog::clear();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the table is missing');
    }

    public function testRendersThePageOfTheApiWithItsColumnsAndALinkToTheNextPage(): void
    {
        RecordingDemoApi::answer('GET', '/v1/plants', RecordingDemoApi::json([
            'items' => [['name' => 'Basil', 'zone' => 'Zone 1', 'plantedOn' => '2026-04-02'], ['name' => 'Kale', 'zone' => 'Zone 3', 'plantedOn' => '2026-03-25']],
            'next' => 'after-kale',
            'previous' => null,
        ]));

        $table = $this->plants()->render()->crawler();

        self::assertSame([['sort' => 'name']], array_column(RecordingDemoApi::requests(), 'query'));
        self::assertSame('Plants', $table->filter('table caption')->text());
        self::assertSame(['Name', 'Zone', 'Planted on'], $table->filter('thead th')->each(static fn(Crawler $head): string => $head->text()));
        self::assertSame(['ascending', null, 'none'], $table->filter('thead th')->each(static fn(Crawler $head): ?string => $head->attr('aria-sort')));
        self::assertSame(
            [['Basil', 'Zone 1', '2026-04-02'], ['Kale', 'Zone 3', '2026-03-25']],
            $table->filter('tbody tr')->each(static fn(Crawler $row): array => $row->filter('td')->each(static fn(Crawler $cell): string => $cell->text())),
        );
        $next = $table->filter('nav[data-slot="pagination"] a[rel="next"]');
        self::assertSame('?cursor=after-kale', $next->attr('href'));
        self::assertSame('goTo', $next->attr('data-live-action-param'));
        self::assertSame('after-kale', $next->attr('data-live-cursor-param'));
        self::assertSame('true', $table->filter('nav[data-slot="pagination"] a[aria-disabled="true"]')->attr('aria-disabled'));
        self::assertCount(0, $table->filter('a[rel="prev"]'));
    }

    public function testNextAsksTheApiForTheReturnedCursorAndPreviousReturnsToThePriorPage(): void
    {
        $table = $this->plants();
        $first = $table->render()->crawler();
        self::assertSame(self::FIRST_PAGE, self::names($first));
        $next = (string) $first->filter('a[rel="next"]')->attr('data-live-cursor-param');

        $second = $table->call('goTo', ['cursor' => $next])->render()->crawler();

        self::assertSame(['sort' => 'name', 'cursor' => $next], array_column(RecordingDemoApi::requests(), 'query')[1] ?? null);
        self::assertSame(self::SECOND_PAGE, self::names($second));
        $previous = (string) $second->filter('a[rel="prev"]')->attr('data-live-cursor-param');
        self::assertSame('?cursor=' . rawurlencode($previous), $second->filter('a[rel="prev"]')->attr('href'));

        $back = $table->call('goTo', ['cursor' => $previous])->render()->crawler();

        self::assertSame(['sort' => 'name', 'cursor' => $previous], array_column(RecordingDemoApi::requests(), 'query')[2] ?? null);
        self::assertSame(self::FIRST_PAGE, self::names($back));
    }

    public function testASortChangeStartsAtTheFirstPageAndIsKeptInTheUrl(): void
    {
        $table = $this->plants();
        $next = (string) $table->render()->crawler()->filter('a[rel="next"]')->attr('data-live-cursor-param');
        $table->call('goTo', ['cursor' => $next]);
        self::assertSame('/_components?cursor=' . rawurlencode($next), $this->browser->getResponse()->headers->get('X-Live-Url'));

        $sorted = $table->call('sortBy', ['column' => 'plantedOn'])->render()->crawler();

        self::assertSame(['sort' => 'plantedOn'], array_column(RecordingDemoApi::requests(), 'query')[2] ?? null);
        self::assertSame('/_components?sort=plantedOn', $this->browser->getResponse()->headers->get('X-Live-Url'));
        self::assertSame(['Rhubarb', 'Mint', 'Chives', 'Garlic', 'Spinach'], self::names($sorted));
        self::assertSame('ascending', $sorted->filter('thead th')->eq(2)->attr('aria-sort'));
        self::assertSame('?sort=-plantedOn', $sorted->filter('thead th')->eq(2)->filter('a')->attr('href'));
        self::assertSame('?sort=name', $sorted->filter('thead th')->eq(0)->filter('a')->attr('href'));

        $table->call('sortBy', ['column' => 'plantedOn']);
        self::assertSame('/_components?sort=-plantedOn', $this->browser->getResponse()->headers->get('X-Live-Url'));
    }

    public function testAReloadOfTheUrlShowsTheSameView(): void
    {
        $table = $this->plants();
        $table->call('sortBy', ['column' => 'plantedOn']);
        $next = (string) $table->render()->crawler()->filter('a[rel="next"]')->attr('data-live-cursor-param');
        $view = self::names($table->call('goTo', ['cursor' => $next])->render()->crawler());
        $url = (string) $this->browser->getResponse()->headers->get('X-Live-Url');
        self::assertSame('/_components?sort=plantedOn&cursor=' . rawurlencode($next), $url);
        RecordingDemoApi::start();

        $page = $this->browser->request('GET', self::APP . $url);

        self::assertResponseIsSuccessful();
        self::assertSame(self::names($page->filter('[data-test="theme-light"] [data-test="data-table"]')), $view);
        $plants = array_values(array_filter(RecordingDemoApi::requests(), static fn(array $request): bool => '/v1/plants' === $request['path']));
        self::assertNotSame([], $plants);
        self::assertSame([['sort' => 'plantedOn', 'cursor' => $next]], array_values(array_unique(array_column($plants, 'query'), SORT_REGULAR)));
    }

    public function testTheLinksOfTheTableWorkWithoutJavaScript(): void
    {
        $page = $this->browser->request('GET', self::COMPONENTS);
        $table = $page->filter('[data-test="theme-light"] [data-test="data-table"]');
        self::assertSame(self::FIRST_PAGE, self::names($table));

        $page = $this->browser->click($table->filter('a[rel="next"]')->link());
        $table = $page->filter('[data-test="theme-light"] [data-test="data-table"]');
        self::assertSame(self::SECOND_PAGE, self::names($table));

        $page = $this->browser->click($table->filter('thead th')->eq(0)->filter('a')->link());
        self::assertSame(self::COMPONENTS . '?sort=-name', $this->browser->getRequest()->getUri());
        self::assertSame(['Tomato', 'Spinach', 'Rhubarb', 'Radish', 'Pumpkin'], self::names($page->filter('[data-test="theme-light"] [data-test="data-table"]')));
    }

    public function testTheLinksOfTheTableKeepTheOtherParametersOfThePage(): void
    {
        $table = $this->browser->request('GET', self::COMPONENTS . '?view=compact&sort=-name')->filter('[data-test="theme-light"] [data-test="data-table"]');
        $next = (string) $table->filter('a[rel="next"]')->attr('data-live-cursor-param');

        self::assertSame('?view=compact&sort=-name&cursor=' . rawurlencode($next), $table->filter('a[rel="next"]')->attr('href'));
        self::assertSame('?view=compact&sort=name', $table->filter('thead th')->eq(0)->filter('a')->attr('href'));

        $this->browser->setServerParameter('HTTP_X_LIVE_URL', '/_components?view=compact');
        $sorted = $this->createLiveComponent('DesignSystem:DemoDataTable', ['source' => 'design_system.demo_plants'], $this->browser)->call('sortBy', ['column' => 'plantedOn'])->render()->crawler();

        self::assertSame('?view=compact&sort=-plantedOn', $sorted->filter('thead th')->eq(2)->filter('a')->attr('href'));
        self::assertStringStartsWith('?view=compact&sort=plantedOn&cursor=', (string) $sorted->filter('a[rel="next"]')->attr('href'));
    }

    public function testASortOfTheUrlThatIsNoSortableColumnIsTheDefaultOrder(): void
    {
        foreach (['zone', '-zone', 'colour', '-', ''] as $sort) {
            RecordingDemoApi::start();
            $page = $this->browser->request('GET', self::COMPONENTS . '?' . http_build_query(['sort' => $sort]));

            self::assertResponseIsSuccessful();
            $plants = array_filter(RecordingDemoApi::requests(), static fn(array $request): bool => '/v1/plants' === $request['path']);
            self::assertSame([['sort' => 'name']], array_values(array_unique(array_column($plants, 'query'), SORT_REGULAR)), $sort);
            self::assertStringStartsWith('?cursor=', (string) $page->filter('[data-test="theme-light"] [data-test="data-table"] a[rel="next"]')->attr('href'), $sort);
        }
    }

    public function testTheParametersOfThePageReachTheSourceWithEveryPageAndSurviveARerender(): void
    {
        $table = $this->createLiveComponent('DesignSystem:DemoDataTable', ['source' => 'design_system.demo_plants', 'parameters' => ['zone' => '1']], $this->browser);
        $first = $table->render()->crawler();
        self::assertSame(['Basil', 'Chives', 'Dill', 'Lettuce', 'Mint'], self::names($first));
        $next = (string) $first->filter('a[rel="next"]')->attr('data-live-cursor-param');

        $second = $table->call('goTo', ['cursor' => $next])->render()->crawler();

        self::assertSame(['Parsley', 'Radish', 'Tomato'], self::names($second));
        self::assertSame([['sort' => 'name', 'zone' => '1'], ['sort' => 'name', 'zone' => '1', 'cursor' => $next]], array_column(RecordingDemoApi::requests(), 'query'));
        self::assertSame('?cursor=' . rawurlencode($next), $first->filter('a[rel="next"]')->attr('href'), 'the parameters stay out of the URL');
    }

    public function testAnEmptyListShowsTheEmptyStateInsteadOfATable(): void
    {
        $harvests = $this->createLiveComponent('DesignSystem:DemoDataTable', ['source' => 'design_system.demo_harvests'], $this->browser)->render()->crawler();

        self::assertCount(0, $harvests->filter('table'));
        self::assertCount(0, $harvests->filter('nav[data-slot="pagination"]'));
        $empty = $harvests->filter('[data-test="empty-state"][data-slot="empty"]');
        self::assertSame('Nothing here yet', $empty->filter('[data-slot="empty-title"]')->text());
        self::assertSame('This list has no entries.', $empty->filter('[data-slot="empty-description"]')->text());
        self::assertSame([['sort' => '-harvestedOn']], array_column(RecordingDemoApi::requests(), 'query'));
    }

    public function testAPendingLoadShowsTheSkeleton(): void
    {
        $page = $this->browser->request('GET', self::COMPONENTS);

        $deferred = $page->filter('[data-test="theme-light"] [data-test="skeletons"] [data-controller="live"]');
        self::assertCount(1, $deferred);
        self::assertCount(1, $deferred->filter('[data-slot="table-skeleton"][role="status"][aria-busy="true"]'));
        self::assertSame('Loading the rows', $deferred->filter('[data-slot="table-skeleton"] .sr-only')->text());
        self::assertCount(0, $deferred->filter('table'));

        $table = $this->plants()->render()->crawler();
        self::assertSame('hide', $table->filter('table')->attr('data-loading'));
        self::assertCount(1, $table->filter('[data-slot="table-skeleton"][data-loading="show"]'));
    }

    public function testThePageFillsTheCellsTheRowActionsAndTheEmptyStateOfItsTables(): void
    {
        $page = $this->browser->request('GET', self::COMPONENTS)->filter('[data-test="theme-light"]');
        $table = $page->filter('[data-test="data-table"]');

        self::assertSame(self::FIRST_PAGE, $table->filter('tbody tr td:first-child > span.font-medium')->each(static fn(Crawler $name): string => $name->text()));
        self::assertSame(['Zone 1', '2026-04-02'], $table->filter('tbody tr')->first()->filter('td')->slice(1, 2)->each(static fn(Crawler $cell): string => $cell->text()));
        self::assertSame('Actions', $table->filter('thead th')->last()->text());
        self::assertSame(
            array_map(static fn(string $name): string => 'Edit ' . $name, self::FIRST_PAGE),
            $table->filter('tbody tr td:last-child button')->each(static fn(Crawler $button): string => (string) $button->attr('aria-label')),
        );
        $empty = $page->filter('[data-test="empty-state"] [data-slot="data-table"] [data-slot="empty"]');
        self::assertSame('No harvest recorded', $empty->filter('[data-slot="empty-title"]')->text());
        self::assertSame('Record a harvest', $empty->filter('[data-slot="empty-content"] button')->text());
    }

    public function testTheTableOfTheAppAnswersOnlyAfterALogin(): void
    {
        $this->browser->request('POST', self::APP . '/_live/DesignSystem:DataTable', ['data' => json_encode(['props' => []])]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->browser->getResponse()->getStatusCode());
        self::assertSame('1', $this->browser->getResponse()->headers->get(LoginEntryPoint::MARKER));
        self::assertFalse($this->browser->getResponse()->headers->has('Location'));
        self::assertSame([], RecordingDemoApi::requests());

        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
        self::signIn($this->browser);
        $table = $this->createLiveComponent('DesignSystem:DataTable', ['source' => 'design_system.demo_plants'], $this->browser)->render()->crawler();

        self::assertSame(self::FIRST_PAGE, self::names($table));
    }

    public function testEachTableAnswersOnlyOnItsOwnRoute(): void
    {
        $props = json_encode(['props' => ['source' => 'design_system.demo_plants']], JSON_THROW_ON_ERROR);

        $this->browser->request('POST', self::COMPONENTS . '/live/DesignSystem:DataTable', ['data' => $props]);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->browser->getResponse()->getStatusCode());
        self::assertSame([], RecordingDemoApi::requests());
    }

    private function plants(): TestLiveComponent
    {
        $this->browser->setServerParameter('HTTP_X_LIVE_URL', '/_components');

        return $this->createLiveComponent('DesignSystem:DemoDataTable', ['source' => 'design_system.demo_plants'], $this->browser);
    }

    /**
     * @return list<string> the first cell of every row
     */
    private static function names(Crawler $table): array
    {
        return $table->filter('tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->first()->text());
    }
}
