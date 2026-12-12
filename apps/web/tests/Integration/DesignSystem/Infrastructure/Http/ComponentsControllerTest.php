<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\DesignSystem\Infrastructure\Http\ComponentsController;
use GardenManager\Web\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;

#[CoversClass(ComponentsController::class)]
final class ComponentsControllerTest extends WebTestCase
{
    private const string PAGE = 'https://app.gm.localtest.me/_components';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        CapturedLog::clear();
    }

    public function testTheDemoAnswersWithoutLoginAndWithoutAnUntranslatedKey(): void
    {
        $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->browser->getCookieJar()->all());
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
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
        yield 'dropdown menu' => ['dropdown-menu', '[data-slot="dropdown-menu"] [role="menu"] [data-slot="dropdown-menu-radio-group"] [role="menuitemradio"]', 2];
        yield 'dialog' => ['dialog', '[data-slot="dialog"] dialog[data-slot="dialog-content"] [data-slot="dialog-title"]', 1];
        yield 'sheet' => ['sheet', '[data-slot="sheet"] dialog[data-slot="sheet-content"] [data-slot="sheet-title"]', 1];
        yield 'toast' => ['toast', '[data-slot="toaster"] button[data-action="click->toast#add"]', 1];
        yield 'sidebar' => ['sidebar', 'aside[data-slot="sidebar"] [data-slot="sidebar-menu-sub"] a[data-slot="sidebar-menu-sub-button"]', 2];
        yield 'text fields' => ['form-fields', '[data-slot="field"] label[data-slot="field-label"] + input[data-slot="input"]', 4];
        yield 'field with an error' => ['form-fields', '[data-slot="field"][data-invalid="true"] [data-slot="field-error"][role="alert"]', 1];
        yield 'textarea' => ['form-fields', '[data-slot="field"] textarea[data-slot="textarea"]', 1];
        yield 'select' => ['form-fields', '[data-slot="field"] select[data-slot="native-select"] option', 3];
        yield 'checkbox' => ['form-fields', '[data-slot="field"][data-orientation="horizontal"] [data-slot="checkbox"] input[type="checkbox"]', 1];
        yield 'errors of a form' => ['form-fields', '[data-test="form-errors"][role="alert"] [data-slot="alert-title"]', 1];
        yield 'field set' => ['field-set', 'fieldset[data-slot="field-set"] legend[data-slot="field-legend"]', 1];
        yield 'table of a list API' => ['data-table', '[data-slot="data-table"] table tbody tr', 5];
        yield 'pagination of the table' => ['data-table', '[data-slot="data-table"] nav[data-slot="pagination"] a[rel="next"]', 1];
        yield 'empty state' => ['empty-state', '[data-slot="data-table"] [data-test="empty-state"] [data-slot="empty-content"] button', 1];
        yield 'skeleton of a table' => ['skeletons', '[data-slot="table-skeleton"][role="status"]', 1];
        yield 'skeleton of a form' => ['skeletons', '[data-slot="form-skeleton"][role="status"]', 1];
        yield 'table of the kit' => ['kit-table', 'table tfoot[data-slot="table-footer"]', 1];
        yield 'pagination of the kit' => ['kit-table', 'nav[data-slot="pagination"] [data-slot="pagination-ellipsis"]', 1];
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

    private const string TEMPLATES = __DIR__ . '/../../../../../templates';

    /**
     * @return iterable<string, array{string, list<string>}> the tag and the data slots of each installed kit component;
     *                                                       of one without a slot of its own, such as
     *                                                       Pagination:Next, the slots of the kit components it renders
     */
    public static function installedComponents(): iterable
    {
        $templates = new Finder()->files()->in(self::TEMPLATES . '/components/ui')->name('*.html.twig')->sortByName();
        foreach ($templates as $template) {
            $slots = self::slots($template->getPathname());
            if ([] === $slots) {
                preg_match_all('/<twig:ui:([\w:]+)/', new Filesystem()->readFile($template->getPathname()), $rendered);
                foreach ($rendered[1] as $component) {
                    $slots = [...$slots, ...self::slots(self::TEMPLATES . '/components/ui/' . str_replace(':', '/', $component) . '.html.twig')];
                }
            }
            yield $template->getRelativePathname() => [
                'ui:' . str_replace('/', ':', substr($template->getRelativePathname(), 0, -strlen('.html.twig'))),
                array_values(array_unique($slots)),
            ];
        }
    }

    /**
     * @return list<string> the data slots a kit template renders itself
     */
    private static function slots(string $template): array
    {
        preg_match_all(
            '/data-slot="([a-z-]+)"|\'data-slot\':\s*\'([a-z-]+)\'|render\(\'data-slot\'\)\|default\(\'([a-z-]+)\'\)/',
            new Filesystem()->readFile($template),
            $matches,
        );

        return array_values(array_filter([...$matches[1], ...$matches[2], ...$matches[3]], static fn(string $slot): bool => '' !== $slot));
    }

    /**
     * A component is used by the templates of the demo, the shell or another kit component, and what it renders shows
     * in both themes. Its slots alone do not tell it apart: Sheet:Content renders the slot of Sheet:Close too.
     *
     * @param list<string> $slots
     */
    #[DataProvider('installedComponents')]
    public function testEveryInstalledComponentIsRenderedInTheLightAndTheDarkTheme(string $tag, array $slots): void
    {
        $users = new Finder()->files()->in([self::TEMPLATES . '/design_system', self::TEMPLATES . '/shell', self::TEMPLATES . '/components'])->name('*.html.twig')
            ->filter(static fn(\SplFileInfo $file): bool => 1 === preg_match(sprintf('/<twig:%s[\s\/>]/', preg_quote($tag, '/')), new Filesystem()->readFile($file->getPathname())));
        self::assertTrue($users->hasResults(), sprintf('no template uses <twig:%s>', $tag));

        self::assertNotSame([], $slots);
        $components = $this->browser->request('GET', self::PAGE);
        $lightShell = $this->browser->request('GET', self::PAGE . '/shell');
        $darkShell = $this->browser->request('GET', self::PAGE . '/shell?theme=dark');
        self::assertCount(1, $darkShell->filter('html.dark'));
        self::assertCount(0, $lightShell->filter('.dark'));

        $selector = implode(', ', array_map(static fn(string $slot): string => sprintf('[data-slot="%s"]', $slot), $slots));
        self::assertGreaterThan(0, $components->filter('[data-test="theme-light"]')->filter($selector)->count() + $lightShell->filter($selector)->count(), 'light');
        self::assertGreaterThan(0, $components->filter('[data-test="theme-dark"]')->filter($selector)->count() + $darkShell->filter($selector)->count(), 'dark');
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
