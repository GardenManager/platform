<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Home\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Home\Infrastructure\Http\LandingController;
use GardenManager\Web\Home\Infrastructure\Navigation\HomeNavigation;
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
 * The landing page inside the app shell of templates/shell/layout.html.twig.
 */
#[CoversClass(LandingController::class)]
#[CoversClass(HomeNavigation::class)]
final class LandingControllerTest extends WebTestCase
{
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
        self::assertSame('true', $signOut->attr('aria-disabled'));

        $main = $page->filter('main#main-content');
        self::assertSame('Signed in as ' . self::IDENTITY_NAME, $main->filter('[data-test="signed-in-as"]')->text());
        self::assertCount(1, $page->filter('#shell-toaster [data-slot="toast-viewport"][role="region"][aria-live="polite"]'));
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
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
