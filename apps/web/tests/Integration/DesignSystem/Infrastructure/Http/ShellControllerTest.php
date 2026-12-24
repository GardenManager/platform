<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\DesignSystem\Infrastructure\Http\ShellController;
use GardenManager\Web\Kernel;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * The shell with a sample user, and the toasts of flash messages and of a Turbo Stream.
 */
#[CoversClass(ShellController::class)]
final class ShellControllerTest extends WebTestCase
{
    private const string APP = 'https://app.gm.localtest.me';
    private const string TURBO_STREAM = 'text/vnd.turbo-stream.html';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        CapturedLog::clear();
    }

    public function testTheShellAnswersWithoutLoginAndWithBreadcrumbsFromItsTemplate(): void
    {
        $page = $this->browser->request('GET', self::APP . '/_components/shell');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->browser->getCookieJar()->all());
        self::assertSame('Alex Gardener', $page->filter('[data-test="user-name"]')->text());
        $crumbs = $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]');
        self::assertSame(['Components', 'App shell'], $crumbs->each(static fn(Crawler $crumb): string => $crumb->text()));
        self::assertSame('/_components', $crumbs->eq(0)->filter('a')->attr('href'));
        self::assertCount(0, $crumbs->eq(1)->filter('a'));
        self::assertCount(0, $page->filter('[data-slot="toast-viewport"] [data-slot="toast"]'));
        self::assertCount(0, $page->filter('[data-test="kept-forms"]'), 'nothing is kept without a user');
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testTheShellIsShownInTheDarkThemeOnRequest(): void
    {
        $light = $this->browser->request('GET', self::APP . '/_components/shell');
        self::assertNull($light->filter('html')->attr('class'));

        $dark = $this->browser->request('GET', self::APP . '/_components/shell?theme=dark');
        self::assertResponseIsSuccessful();
        self::assertSame('dark', $dark->filter('html')->attr('class'));
        self::assertCount(1, $dark->filter('html.dark aside[data-test="shell-sidebar"]'));
        self::assertCount(1, $dark->filter('html.dark #shell-toaster'));
        self::assertSame('Toggle sidebar', $dark->filter('aside[data-test="shell-sidebar"] button[data-slot="sidebar-rail"]')->attr('aria-label'));
    }

    public function testAFlashMessageSetBeforeARedirectIsAToastOfItsType(): void
    {
        $this->browser->request('POST', self::APP . '/_components/shell/flash');

        self::assertResponseRedirects('/_components/shell', Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertCount(0, $page->filter('#shell-toaster [data-slot="toast-viewport"] *'), 'the live region is empty until the page has loaded');
        $template = $page->filter('template[data-test="flash-toasts"]');
        self::assertSame('flash-toasts', $template->attr('data-controller'));
        self::assertSame('#shell-toaster [data-slot=toast-viewport]', $template->attr('data-flash-toasts-region-value'));
        self::assertNotNull($template->attr('data-turbo-temporary'));
        $toasts = FlashToasts::of($page);
        self::assertSame([
            ['error', 'Valve 3 did not respond'],
            ['warning', 'Soil moisture sensor 2 is offline'],
            ['info', 'Rain is expected tomorrow'],
            ['success', 'Watering schedule saved'],
        ], FlashToasts::typesAndTitles($page));
        foreach ($toasts as $toast) {
            $toast = new Crawler($toast);
            self::assertSame('5000', $toast->attr('data-toast-duration'));
            self::assertNotNull($toast->attr('data-turbo-temporary'));
            self::assertCount(1, $toast->filter(sprintf('[data-slot="toast-icon"][data-type="%s"] svg', $toast->attr('data-type'))));
            $close = $toast->filter('button[data-slot="toast-close"]');
            self::assertSame('Close notification', $close->attr('aria-label'));
            self::assertStringContainsString('click->toast#close', (string) $close->attr('data-action'));
        }
        self::assertSame('alert', $toasts->eq(0)->attr('role'));
        self::assertSame('5000', $page->filter('#shell-toaster')->attr('data-toast-duration-value'));
        self::assertSame('toast', $page->filter('#shell-toaster')->attr('data-controller'));
        self::assertNotNull($page->filter('#shell-toaster')->attr('data-turbo-permanent'));

        $again = $this->browser->request('GET', self::APP . '/_components/shell');
        self::assertCount(0, $again->filter('template[data-test="flash-toasts"]'));
        self::assertCount(0, $again->filter('[data-slot="toast-viewport"] [data-slot="toast"]'));
    }

    public function testATurboStreamPrependsAToastToTheToasterOfTheShell(): void
    {
        $this->browser->request('POST', self::APP . '/_components/shell/stream', server: ['HTTP_ACCEPT' => self::TURBO_STREAM . ', text/html, application/xhtml+xml']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', self::TURBO_STREAM . '; charset=UTF-8');
        $stream = new Crawler((string) $this->browser->getResponse()->getContent());
        $prepend = $stream->filter('turbo-stream[action="prepend"]');
        self::assertCount(1, $prepend);
        $target = (string) $prepend->attr('targets');
        $toast = new Crawler($prepend->filter('template')->html());
        self::assertSame('info', $toast->filter('[data-slot="toast"]')->attr('data-type'));
        self::assertSame('This toast came through a Turbo Stream', $toast->filter('[data-slot="toast-title"]')->text());
        self::assertSame('Close notification', $toast->filter('[data-slot="toast-close"]')->attr('aria-label'));

        $page = $this->browser->request('GET', self::APP . '/_components/shell');
        self::assertCount(1, $page->filter($target));
        self::assertSame('toast-viewport', $page->filter($target)->attr('data-slot'));
    }

    public function testWithoutTurboTheStreamRedirectsToTheShell(): void
    {
        $this->browser->request('POST', self::APP . '/_components/shell/stream');

        self::assertResponseRedirects('/_components/shell', Response::HTTP_SEE_OTHER);
    }

    public function testTheDarkShellStaysDarkAfterItsDemoActions(): void
    {
        $page = $this->browser->request('GET', self::APP . '/_components/shell?theme=dark');
        self::assertSame('/_components/shell/flash?theme=dark', $page->filter('form[data-test="flash"]')->attr('action'));
        self::assertSame('/_components/shell/stream?theme=dark', $page->filter('form[data-test="stream"]')->attr('action'));

        $this->browser->request('POST', self::APP . '/_components/shell/flash?theme=dark');
        self::assertResponseRedirects('/_components/shell?theme=dark', Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame('dark', $page->filter('html')->attr('class'));
        self::assertCount(4, FlashToasts::of($page));

        $this->browser->request('POST', self::APP . '/_components/shell/stream?theme=dark');
        self::assertResponseRedirects('/_components/shell?theme=dark', Response::HTTP_SEE_OTHER);
    }

    public function testTheShellDemoDoesNotExistInProduction(): void
    {
        $kernel = new Kernel('prod', false);
        $kernel->boot();

        try {
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            foreach (['design_system_shell', 'design_system_shell_flash', 'design_system_shell_stream'] as $route) {
                self::assertNull($router->getRouteCollection()->get($route), $route);
            }
        } finally {
            $kernel->shutdown();
        }
    }
}
