<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Http;

use GardenManager\Web\DesignSystem\Infrastructure\Http\ComponentsController;
use GardenManager\Web\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

#[CoversClass(ComponentsController::class)]
final class ComponentsControllerTest extends WebTestCase
{
    private const string PAGE = 'https://app.gm.localtest.me/_components';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheDemoAnswersWithoutLoginAndWithoutAnUntranslatedKey(): void
    {
        $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->browser->getCookieJar()->all());
        self::assertStringNotContainsString('design_system.', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function components(): iterable
    {
        yield 'button' => ['button', 'button[data-slot="button"]', 10];
        yield 'badge' => ['badge', 'span[data-slot="badge"]', 6];
        yield 'label' => ['field', 'label[data-slot="label"]', 3];
        yield 'input' => ['field', 'input[data-slot="input"]', 3];
        yield 'card' => ['card', 'div[data-slot="card"] div[data-slot="card-header"] div[data-slot="card-title"]', 1];
        yield 'alert' => ['alert', 'div[data-slot="alert"][role="alert"] div[data-slot="alert-title"]', 2];
        yield 'breadcrumb' => ['breadcrumb', 'nav[data-slot="breadcrumb"] [data-slot="breadcrumb-item"]', 4];
        yield 'separator' => ['separator', '[data-slot="separator"]', 2];
        yield 'dropdown menu' => ['dropdown-menu', '[data-slot="dropdown-menu"] [role="menu"] [role="menuitem"]', 3];
        yield 'dialog' => ['dialog', '[data-slot="dialog"] dialog[data-slot="dialog-content"] [data-slot="dialog-title"]', 1];
        yield 'sheet' => ['sheet', '[data-slot="sheet"] dialog[data-slot="sheet-content"] [data-slot="sheet-title"]', 1];
        yield 'toast' => ['toast', '[data-slot="toaster"] button[data-action="click->toast#add"]', 1];
        yield 'sidebar' => ['sidebar', 'a[href="/_components/shell"]', 1];
    }

    #[DataProvider('components')]
    public function testEveryComponentIsShownInTheLightAndTheDarkTheme(string $section, string $selector, int $count): void
    {
        $page = $this->browser->request('GET', self::PAGE);

        foreach (['light', 'dark'] as $theme) {
            self::assertCount($count, $page->filter(sprintf('[data-test="theme-%s"] [data-test="%s"] %s', $theme, $section, $selector)), $theme);
        }
        self::assertCount(1, $page->filter('section.dark[data-test="theme-dark"]'));
        self::assertCount(0, $page->filter('[data-test="theme-light"].dark, [data-test="theme-light"] .dark'));
    }

    public function testTheVariantsOfTheKitRenderTheirOwnClasses(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $light = $page->filter('[data-test="theme-light"]');

        self::assertStringContainsString('bg-primary', (string) $light->filter('button[data-variant="default"]')->attr('class'));
        self::assertStringContainsString('text-destructive', (string) $light->filter('button[data-variant="destructive"]')->attr('class'));
        self::assertStringContainsString('border-input', (string) $light->filter('input[data-slot="input"]')->first()->attr('class'));
        self::assertSame('true', $light->filter('input[data-slot="input"]')->eq(1)->attr('aria-invalid'));
        self::assertNotNull($light->filter('input[data-slot="input"]')->eq(2)->attr('disabled'));
    }

    public function testThePageLoadsTheStylesAndTheScriptsOfTheImportMap(): void
    {
        $page = $this->browser->request('GET', self::PAGE);

        $stylesheet = (string) $page->filter('link[rel="stylesheet"]')->attr('href');
        self::assertMatchesRegularExpression('#^/assets/styles/app-[\w-]+\.css$#', $stylesheet);
        $importMap = json_decode($page->filter('script[type="importmap"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($importMap);
        self::assertIsArray($importMap['imports'] ?? null);
        self::assertArrayHasKey('@hotwired/turbo', $importMap['imports']);
        self::assertArrayHasKey('@hotwired/stimulus', $importMap['imports']);
        self::assertArrayHasKey('app', $importMap['imports']);
    }

    public function testTheLinkedStylesheetIsServed(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $this->browser->request('GET', 'https://app.gm.localtest.me' . $page->filter('link[rel="stylesheet"]')->attr('href'));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/css');
        self::assertStringContainsString('--primary:', $this->browser->getInternalResponse()->getContent());
    }

    public function testTheDemoDoesNotExistInProduction(): void
    {
        $kernel = new Kernel('prod', false);
        $kernel->boot();

        try {
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            self::assertNull($router->getRouteCollection()->get('design_system_components'));
            self::assertNotNull($router->getRouteCollection()->get('home_landing'));
        } finally {
            $kernel->shutdown();
        }
    }
}
