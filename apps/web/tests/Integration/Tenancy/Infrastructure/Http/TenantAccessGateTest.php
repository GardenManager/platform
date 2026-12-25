<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Home\Infrastructure\Http\TenantHomeController;
use GardenManager\Web\Home\Infrastructure\Navigation\HomeNavigation;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use GardenManager\Web\Tenancy\Infrastructure\Http\CheckedTenant;
use GardenManager\Web\Tenancy\Infrastructure\Http\OpenedPages;
use GardenManager\Web\Tenancy\Infrastructure\Http\TenantAccessGate;
use GardenManager\Web\Tenancy\Infrastructure\Http\UserTenants;
use GardenManager\Web\Tenancy\Infrastructure\Navigation\TenancyNavigation;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tenancy\Infrastructure\Twig\TenantSwitcher;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * A tenant page opens only for one of the user's active tenants, shows its name and the tenant switcher, and makes it
 * the last-used tenant.
 */
#[CoversClass(TenantAccessGate::class)]
#[CoversClass(CheckedTenant::class)]
#[CoversClass(UserTenants::class)]
#[CoversClass(OpenedPages::class)]
#[CoversClass(LastUsedTenant::class)]
#[CoversClass(TenantHomeController::class)]
#[CoversClass(HomeNavigation::class)]
#[CoversClass(TenancyNavigation::class)]
#[CoversClass(TenantSwitcher::class)]
#[CoversClass(TurboRequest::class)]
final class TenantAccessGateTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string SOUTH = '01JF3Q7X8Y9Z0A1B2C3D4E5FBN';
    private const string WEST = '01JF3Q7X8Y9Z0A1B2C3D4E5FER';
    private const string EAST = '01JF3Q7X8Y9Z0A1B2C3D4E5FCP';
    private const string FOREIGN = '01JF3Q7X8Y9Z0A1B2C3D4E5FDQ';

    private KernelBrowser $browser;
    private Redis $redis;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->redis = Valkey::connect();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice From Identity');
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::SOUTH, 'name' => 'South plots', 'status' => 'suspended'],
            ['id' => self::WEST, 'name' => 'West plots', 'status' => 'deleting'],
            ['id' => self::EAST, 'name' => 'East plots', 'status' => 'active'],
        ]);
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testATenantOfTheUserShowsItsNameInsideTheShellAndBecomesTheLastUsedTenant(): void
    {
        $page = $this->browser->request('GET', self::APP . '/t/' . StubIdentityApi::TENANT_ID);

        self::assertResponseIsSuccessful();
        self::assertSame('North plots', $page->filter('main [data-test="tenant-name"]')->text());
        self::assertSame('Signed in as Alice From Identity', $page->filter('main [data-test="signed-in-as"]')->text());
        self::assertSame('North plots', $page->filter('[data-test="breadcrumbs"] [data-slot="breadcrumb-page"]')->text());
        self::assertSame(StubIdentityApi::TENANT_ID, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        $this->assertTtlOfThirtyDays();

        self::assertSame(
            [
                ['/t/' . StubIdentityApi::TENANT_ID, 'Home', 'page'],
                ['/t/' . StubIdentityApi::TENANT_ID . '/audit-log', 'Audit log', ''],
                ['/t/' . StubIdentityApi::TENANT_ID . '/members', 'Access', ''],
                ['/t/' . StubIdentityApi::TENANT_ID . '/settings', 'Settings', ''],
            ],
            $page->filter('[data-test="navigation"] a[data-slot="sidebar-menu-button"]')->each(
                static fn(Crawler $entry): array => [(string) $entry->attr('href'), trim($entry->text()), (string) $entry->attr('aria-current')],
            ),
        );
    }

    public function testTheSwitcherShowsTheCurrentTenantAndLinksEveryActiveTenantOfTheFirstPage(): void
    {
        $page = $this->browser->request('GET', self::APP . '/t/' . self::EAST);

        $switcher = $page->filter('header [data-test="tenant-switcher"]');
        self::assertSame('Current tenant: East plots', trim($switcher->filter('[data-test="tenant-switcher-trigger"]')->text()));
        self::assertSame('East plots', $switcher->filter('[data-test="current-tenant"]')->text());
        self::assertSame(
            [['/t/' . StubIdentityApi::TENANT_ID, 'North plots', 'false']],
            $switcher->filter('[role="menu"] a[data-test="tenant-switcher-item"]')->each(
                static fn(Crawler $item): array => [(string) $item->attr('href'), trim($item->text()), (string) $item->attr('aria-current')],
            ),
            'the first page of two tenants, one of which is suspended',
        );
        self::assertSame('/', $switcher->filter('a[data-test="tenant-switcher-all"]')->attr('href'));
        self::assertSame('See all your tenants', trim($switcher->filter('a[data-test="tenant-switcher-all"]')->text()));
        self::assertCount(0, $switcher->filter('[data-test="tenant-switcher-create"]'), 'the cell of the tests is invite-only');
    }

    public function testATenantThatTheUserOnlyAdministersIsLetInMarkedInTheSwitcherAndBecomesTheLastUsedTenant(): void
    {
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::EAST, 'name' => 'East plots', 'status' => 'active', 'access' => 'organization-admin'],
        ]);

        $page = $this->browser->request('GET', self::APP . '/t/' . self::EAST);

        self::assertResponseIsSuccessful();
        self::assertSame('East plots', $page->filter('main [data-test="tenant-name"]')->text());
        self::assertSame(self::EAST, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame(
            [['North plots', 0], ['East plots Organization admin', 1]],
            $page->filter('[data-test="tenant-switcher-item"]')->each(
                static fn(Crawler $item): array => [trim($item->text()), $item->filter('[data-test="tenant-switcher-administered"]')->count()],
            ),
        );
    }

    public function testATenantOfAnOrganizationThatTheUserNoLongerAdministersRedirectsTheNextRequestWithAWarning(): void
    {
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::EAST, 'name' => 'East plots', 'status' => 'active', 'access' => 'organization-admin'],
        ]);
        $this->browser->request('GET', self::APP . '/t/' . self::EAST);
        self::assertResponseIsSuccessful();
        StubIdentityApi::tenants([['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active']]);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST . '/settings');

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        $page = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame([['warning', 'That tenant is not available to you. Choose one of yours.']], array_slice(FlashToasts::typesAndTitles($page), 0, 1));
        self::assertSame(['North plots'], $page->filter('[data-test="my-tenants"] [data-test="tenant-link"]')->each(static fn(Crawler $link): string => $link->text()));
    }

    public function testTheCurrentTenantOnTheFirstPageIsMarked(): void
    {
        $page = $this->browser->request('GET', self::APP . '/t/' . StubIdentityApi::TENANT_ID);

        self::assertSame('page', $page->filter('[data-test="tenant-switcher-item"][href="/t/' . StubIdentityApi::TENANT_ID . '"]')->attr('aria-current'));
        self::assertCount(1, $page->filter('[data-test="tenant-switcher-item"][aria-current="page"] svg'));
    }

    #[TestWith([self::FOREIGN, 'That tenant is not available to you. Choose one of yours.'], 'not a tenant of the user')]
    #[TestWith([self::SOUTH, 'That tenant is suspended. Ask the people who run this installation when it will be available again.'], 'suspended')]
    #[TestWith([self::WEST, 'That tenant is being deleted.'], 'being deleted')]
    public function testAnyOtherTenantRedirectsToTheLandingPageWithAWarningAndIsForgotten(string $tenant, string $warning): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, $tenant);

        foreach (['GET', 'POST'] as $method) {
            $this->browser->request($method, self::APP . '/t/' . $tenant . '/settings', server: ['HTTP_ORIGIN' => self::APP]);
            self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        }

        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        $page = $this->browser->followRedirect();
        self::assertSame([['warning', $warning]], array_slice(FlashToasts::typesAndTitles($page), 0, 1));
        self::assertNotContains(['PATCH', StubIdentityApi::BASE_URI . 'v1/tenants/' . $tenant], array_map(static fn(array $request): array => [$request['method'], $request['url']], StubIdentityApi::requests()));
    }

    public function testATenantThatIsNotTheLastUsedOneLeavesTheLastUsedTenant(): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, self::EAST);

        $this->browser->request('GET', self::APP . '/t/' . self::FOREIGN);

        self::assertSame(self::EAST, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
    }

    public function testAPageOfTheLastUsedTenantExtendsItsLife(): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, self::EAST);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST . '/settings');

        self::assertSame(self::EAST, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        $this->assertTtlOfThirtyDays();
    }

    public function testAPrefetchFromAPageOfTheSameTenantCountsAsUsingIt(): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, StubIdentityApi::TENANT_ID);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST . '/settings', server: ['HTTP_X_SEC_PURPOSE' => 'prefetch', 'HTTP_REFERER' => self::APP . '/t/' . self::EAST]);

        self::assertSame(self::EAST, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID), 'another browser wrote the other tenant');
        $this->assertTtlOfThirtyDays();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherReferers(): iterable
    {
        yield 'the landing page' => [self::APP . '/'];
        yield 'a page of another tenant' => [self::APP . '/t/' . StubIdentityApi::TENANT_ID . '/settings'];
        yield 'another host' => ['https://elsewhere.test/t/' . self::EAST];
    }

    #[DataProvider('otherReferers')]
    public function testAPrefetchFromAnyOtherPageDoesNotCount(string $referer): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, StubIdentityApi::TENANT_ID);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST, server: ['HTTP_X_SEC_PURPOSE' => 'prefetch', 'HTTP_REFERER' => $referer]);

        self::assertResponseIsSuccessful();
        self::assertSame(StubIdentityApi::TENANT_ID, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
    }

    public function testATenantThatAnotherBrowserReplacedIsWrittenAgainByThePageOfThisOne(): void
    {
        $this->browser->request('GET', self::APP . '/t/' . self::EAST);
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, StubIdentityApi::TENANT_ID);

        $this->browser->request('GET', self::APP . '/t/' . self::EAST . '/settings');

        self::assertSame(self::EAST, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        $this->assertTtlOfThirtyDays();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function prefetches(): iterable
    {
        yield 'Turbo' => ['HTTP_X_SEC_PURPOSE', 'prefetch'];
        yield 'a speculation rule' => ['HTTP_SEC_PURPOSE', 'prefetch;prerender'];
    }

    #[DataProvider('prefetches')]
    public function testAPrefetchOfATenantPageLeavesTheLastUsedTenantAndTheFlashMessages(string $header, string $value): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, self::FOREIGN);

        $page = $this->browser->request('GET', self::APP . '/t/' . self::EAST, server: [$header => $value]);
        self::assertResponseIsSuccessful();
        self::assertSame('East plots', $page->filter('[data-test="tenant-name"]')->text());
        $this->browser->request('GET', self::APP . '/t/' . self::FOREIGN, server: [$header => $value]);
        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);

        self::assertSame(self::FOREIGN, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([], FlashToasts::typesAndTitles($this->browser->request('GET', self::APP . '/')));
    }

    public function testTheLinksOfTheSwitcherAreNotPrefetchedAndMarkTheTenantOfThePage(): void
    {
        $page = $this->browser->request('GET', self::APP . '/t/' . StubIdentityApi::TENANT_ID . '/settings');

        $items = $page->filter('[data-test="tenant-switcher-item"]');
        self::assertSame(['false'], $items->each(static fn(Crawler $item): string => (string) $item->attr('data-turbo-prefetch')));
        self::assertSame(['true'], $items->each(static fn(Crawler $item): string => (string) $item->attr('aria-current')), 'only the home page of the tenant is the current page');
    }

    public function testATenantLessPageReadsNoTenant(): void
    {
        $before = count(StubIdentityApi::requests());

        $this->browser->request('GET', self::APP . '/tenancy-probe');

        self::assertResponseIsSuccessful();
        self::assertCount($before, StubIdentityApi::requests());
    }

    private function assertTtlOfThirtyDays(): void
    {
        $ttl = $this->redis->ttl(LastUsedTenant::PREFIX . self::PRINCIPAL_ID);
        self::assertIsInt($ttl);
        self::assertGreaterThan(30 * 24 * 3600 - 60, $ttl);
    }
}
