<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Home\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Home\Infrastructure\Http\LandingController;
use GardenManager\Web\Home\Infrastructure\Navigation\HomeNavigation;
use GardenManager\Web\Tenancy\Infrastructure\Table\MyTenantsTable;
use GardenManager\Web\Tenancy\Infrastructure\Twig\TenantSwitcher;
use GardenManager\Web\Tests\Fixture\SelfSignUp;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The landing page inside the app shell of templates/shell/layout.html.twig, which lists the tenants of the user.
 */
#[CoversClass(LandingController::class)]
#[CoversClass(HomeNavigation::class)]
#[CoversClass(MyTenantsTable::class)]
#[CoversClass(TenantSwitcher::class)]
final class LandingControllerTest extends WebTestCase
{
    use SelfSignUp;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    /** The name in the claims of the login, which the session keeps. */
    private const string SESSION_NAME = 'Alice Example';
    /** The name identity keeps, which differs here to tell the two apart. */
    private const string IDENTITY_NAME = 'Alice Renamed';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, self::SESSION_NAME);
        StubIdentityApi::start(self::PRINCIPAL_ID, self::IDENTITY_NAME);
        CapturedLog::clear();
    }

    public function testTheLandingPageRendersInsideTheShell(): void
    {
        $page = $this->landingPage();

        $sidebar = $page->filter('aside[data-test="shell-sidebar"]');
        self::assertCount(1, $sidebar);
        $home = $sidebar->filter('nav[aria-label="Main navigation"] [data-test="navigation"] a[data-slot="sidebar-menu-button"]');
        self::assertCount(1, $home);
        self::assertSame('/', $home->attr('href'));
        self::assertSame('Home', trim($home->text()));
        self::assertSame('true', $home->attr('data-active'));
        self::assertSame('page', $home->attr('aria-current'));
        self::assertCount(1, $home->filter('svg[aria-hidden="true"]'));

        $header = $page->filter('header[data-test="shell-header"]');
        self::assertCount(1, $header);
        self::assertSame('shell', $header->filter('button[data-test="sidebar-trigger"]')->attr('aria-controls'));
        $crumbs = $header->filter('nav[data-test="breadcrumbs"][aria-label="Breadcrumb"] li[data-slot="breadcrumb-item"]');
        self::assertCount(1, $crumbs);
        self::assertSame('Home', $crumbs->filter('[data-slot="breadcrumb-page"][aria-current="page"]')->text());

        self::assertSame(self::SESSION_NAME, $header->filter('[data-test="user-menu"] [data-test="user-name"]')->text());
        $signOut = $header->filter('[data-test="user-menu"] [role="menu"] [data-test="sign-out"]');
        self::assertSame('Sign out', trim($signOut->text()));
        self::assertSame('false', $signOut->attr('aria-disabled'));

        $main = $page->filter('main#main-content');
        self::assertSame('Signed in as ' . self::IDENTITY_NAME, $main->filter('[data-test="signed-in-as"]')->text());
        self::assertCount(1, $page->filter('#shell-toaster [data-slot="toast-viewport"][role="region"][aria-live="polite"]'));
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testTheLandingPageListsTheTenantsOfTheUserPageByPage(): void
    {
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => StubIdentityApi::CREATED_TENANT_ID, 'name' => 'South plots', 'status' => 'suspended', 'access' => 'organization-admin'],
            ['id' => StubIdentityApi::SIGNED_UP_TENANT_ID, 'name' => 'East plots', 'status' => 'provisioning'],
            ['id' => StubIdentityApi::ORGANIZATION_ID, 'name' => 'West plots', 'status' => 'failed'],
        ]);

        $page = $this->landingPage();

        $table = $page->filter('[data-test="my-tenants"] table');
        self::assertSame('Your tenants', $table->filter('caption')->text());
        self::assertSame(['Name', 'Status', 'Access'], $table->filter('thead th')->each(static fn(Crawler $header): string => trim($header->text())));
        self::assertSame(
            [
                ['North plots', '/t/' . StubIdentityApi::TENANT_ID, 'Active', 'Member', 'member', 0],
                ['South plots', null, 'Suspended', 'Organization admin', 'organization-admin', 1],
            ],
            $table->filter('tbody tr')->each(static fn(Crawler $row): array => [
                trim($row->filter('td')->eq(0)->text()),
                $row->filter('[data-test="tenant-link"]')->count() > 0 ? $row->filter('[data-test="tenant-link"]')->attr('href') : null,
                trim($row->filter('td')->eq(1)->text()),
                trim($row->filter('td')->eq(2)->text()),
                (string) $row->filter('[data-test="tenant-access"]')->attr('data-access'),
                $row->filter('[data-slot="badge"]')->count(),
            ]),
        );
        self::assertCount(1, $page->filter('[data-test="my-tenants"] a[href*="cursor=page-1"]'), 'a link to the next page');
        self::assertSame(['false'], $table->filter('[data-test="tenant-link"]')->each(static fn(Crawler $link): string => (string) $link->attr('data-turbo-prefetch')));
        $this->browser->request('GET', self::APP . '/?cursor=page-1');
        self::assertSame(
            [['East plots', 'Being set up'], ['West plots', 'Setup failed']],
            $this->browser->getCrawler()->filter('[data-test="my-tenants"] tbody tr')->each(static fn(Crawler $row): array => [$row->filter('[data-test="tenant-unavailable"]')->text(), trim($row->filter('td')->eq(1)->text())]),
        );
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-test="tenant-link"]'));
        self::assertSame('Choose a tenant', trim($page->filter('[data-test="tenant-switcher-trigger"]')->text()));
        self::assertCount(0, $page->filter('[data-test="create-organization"]'), 'the cell of the tests is invite-only');
    }

    public function testInASelfSignUpCellTheLandingPageOffersANewOrganization(): void
    {
        self::selfSignUp(true);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();

        $page = $this->landingPage();
        self::selfSignUp(false);

        self::assertSame('/organizations/new', $page->filter('a[data-test="create-organization"]')->attr('href'));
        self::assertSame('/organizations/new', $page->filter('a[data-test="tenant-switcher-create"]')->attr('href'));
    }

    public function testAUserWithoutATenantGoesToTheOnboarding(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::tenants([]);

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseRedirects('/welcome');
    }

    public function testTheSkipLinkComesFirstThenTheNavigationTheHeaderAndTheContent(): void
    {
        $page = $this->landingPage();

        $order = $page->filterXPath('//body//*[@data-test="skip-link" or @data-test="navigation" or @data-test="shell-header" or @id="main-content"]');
        self::assertSame(['skip-link', 'navigation', 'shell-header', 'main-content'], $order->each(
            static fn(Crawler $element): string => (string) ($element->attr('id') ?? $element->attr('data-test')),
        ));
        $skip = $page->filter('body > a')->first();
        self::assertSame('#main-content', $skip->attr('href'));
        self::assertSame('Skip to content', $skip->text());
        self::assertSame('-1', $page->filter('main#main-content')->attr('tabindex'));
    }

    public function testBelowTheTabletBreakpointTheSidebarIsADrawerThatEscapeCloses(): void
    {
        $page = $this->landingPage();

        $provider = $page->filter('[data-slot="sidebar-provider"]#shell');
        self::assertSame('sidebar', $provider->attr('data-controller'));
        self::assertSame('768', $provider->attr('data-sidebar-mobile-breakpoint-value'));
        self::assertStringContainsString('click->sidebar#toggle', (string) $provider->filter('header [data-test="sidebar-trigger"]')->attr('data-action'));

        $desktop = $provider->filter('aside[data-slot="sidebar-container"]');
        self::assertContains('hidden', self::classes($desktop));
        self::assertContains('md:flex', self::classes($desktop));

        $sheet = $provider->filter('[data-slot="sheet"][data-controller="dialog"]');
        self::assertContains('md:hidden', self::classes($sheet));
        $drawer = $sheet->filter('dialog#sheet-shell-mobile[data-side="left"][data-dialog-target="dialog"]');
        self::assertCount(1, $drawer);
        self::assertSame('any', $drawer->attr('closedby'));
        self::assertStringContainsString('keydown.esc->dialog#close', (string) $drawer->attr('data-action'));
        self::assertSame('Sidebar', $drawer->filter('#' . $drawer->attr('aria-labelledby'))->text());
        self::assertSame('The navigation of the application.', $drawer->filter('#' . $drawer->attr('aria-describedby'))->text());
        self::assertCount(1, $drawer->filter('[data-slot="sidebar-mobile-inner"]'));
    }

    public function testTheStimulusControllersOfTheShellAreLoaded(): void
    {
        $assets = self::getContainer()->get(AssetMapperInterface::class);
        self::assertInstanceOf(AssetMapperInterface::class, $assets);
        $controllers = (string) $assets->getAsset('@symfony/stimulus-bundle/controllers.js')?->content;

        foreach (['sidebar', 'dialog', 'dropdown-menu', 'toast'] as $controller) {
            self::assertStringContainsString(sprintf('"%s"', $controller), $controllers);
        }
    }

    public function testACollapsedSidebarIsRenderedCollapsed(): void
    {
        $this->landingPage();
        $this->browser->getCookieJar()->set(new Cookie('gm_sidebar', 'collapsed', domain: 'app.gm.localtest.me'));

        $page = $this->browser->request('GET', self::APP . '/');

        self::assertSame('collapsed', $page->filter('#shell')->attr('data-state'));
        self::assertSame('false', $page->filter('[data-test="sidebar-trigger"]')->attr('aria-expanded'));
    }

    private function landingPage(): Crawler
    {
        self::signIn($this->browser);
        self::assertResponseIsSuccessful();

        return $this->browser->getCrawler();
    }

    /**
     * @return list<string>
     */
    private static function classes(Crawler $element): array
    {
        $classes = preg_split('/\s+/', trim((string) $element->attr('class')), flags: PREG_SPLIT_NO_EMPTY);

        return false === $classes ? [] : $classes;
    }
}
