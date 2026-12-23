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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
        yield 'button' => ['button', 'button[data-slot="button"]', 12];
        yield 'icon button with its name' => ['button', 'button[data-slot="button"][data-size="icon"][aria-label] svg[aria-hidden="true"]', 1];
        yield 'loading button' => ['button', 'button[data-slot="button"][disabled][aria-busy="true"] svg.animate-spin', 1];
        yield 'badge' => ['badge', 'span[data-slot="badge"]', 6];
        yield 'label' => ['field', 'label[data-slot="label"]', 3];
        yield 'input' => ['field', 'input[data-slot="input"]', 3];
        yield 'textarea of the kit' => ['textarea', 'label[data-slot="label"] + textarea[data-slot="textarea"]', 3];
        yield 'invalid textarea' => ['textarea', 'textarea[data-slot="textarea"][aria-invalid="true"]', 1];
        yield 'disabled textarea' => ['textarea', 'textarea[data-slot="textarea"][disabled]', 1];
        yield 'checkbox of the kit' => ['checkbox', '[data-slot="checkbox"] + label[data-slot="label"]', 4];
        yield 'checked checkbox' => ['checkbox', '[data-slot="checkbox"] input[type="checkbox"][checked]', 2];
        yield 'invalid checkbox' => ['checkbox', '[data-slot="checkbox"] input[type="checkbox"][aria-invalid="true"]', 1];
        yield 'disabled checkbox' => ['checkbox', '[data-slot="checkbox"] input[type="checkbox"][disabled]', 1];
        yield 'native select' => ['native-select', 'label[data-slot="label"] + [data-slot="native-select-wrapper"] select[data-slot="native-select"] option', 6];
        yield 'invalid native select' => ['native-select', 'select[data-slot="native-select"][aria-invalid="true"]', 1];
        yield 'disabled native select' => ['native-select', 'select[data-slot="native-select"][disabled]', 1];
        yield 'card' => ['card', 'div[data-slot="card"] div[data-slot="card-header"] div[data-slot="card-title"]', 1];
        yield 'alert' => ['alert', 'div[data-slot="alert"][role="alert"] div[data-slot="alert-title"]', 2];
        yield 'breadcrumb' => ['breadcrumb', 'nav[data-slot="breadcrumb"] [data-slot="breadcrumb-item"]', 4];
        yield 'separator' => ['separator', '[data-slot="separator"]', 2];
        yield 'dropdown menu' => ['dropdown-menu', '[data-slot="dropdown-menu"] [role="menu"] [data-slot="dropdown-menu-radio-group"] [role="menuitemradio"]', 2];
        yield 'dialog' => ['dialog', '[data-slot="dialog"] dialog[data-slot="dialog-content"] [data-slot="dialog-title"]', 1];
        yield 'sheet' => ['sheet', '[data-slot="sheet"] dialog[data-slot="sheet-content"] [data-slot="sheet-title"]', 1];
        yield 'toast' => ['toast', '[data-slot="toaster"] button[data-action="click->toast#add"]', 5];
        yield 'toast of each type' => ['toast', '[data-slot="toaster"] button[data-toast-type-param="success"] ~ button[data-toast-type-param="info"] ~ button[data-toast-type-param="warning"] ~ button[data-toast-type-param="error"]', 1];
        yield 'loading toast' => ['toast', '[data-slot="toaster"] button[data-action="click->toast#promise"]', 1];
        yield 'sidebar' => ['sidebar', 'aside[data-slot="sidebar"] [data-slot="sidebar-menu-sub"] a[data-slot="sidebar-menu-sub-button"]', 2];
        yield 'text fields' => ['form-fields', '[data-slot="field"] label[data-slot="field-label"] + input[data-slot="input"]', 5];
        yield 'field beside a value saved meanwhile' => ['form-fields', '[data-slot="field"] [data-test="saved-value"]', 1];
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
        yield 'app shell' => ['shell', 'a[data-slot="button"][href^="/_components/shell?theme="]', 1];
        yield 'error pages' => ['error-pages', 'a[data-slot="button"][href^="/_components/errors/api/"]', 5];
        yield 'error demo' => ['error-pages', 'a[data-slot="button"][href^="/_components/errors?theme="]', 1];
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

    /**
     * @return iterable<string, array{string}> the tag of every component in the directories of the kit, the design
     *                                         system and the shell, without its parts, such as ui:Dialog for
     *                                         ui/Dialog.html.twig and ui/Dialog/
     */
    public static function galleryComponents(): iterable
    {
        foreach (['ui' => 'ui', 'DesignSystem' => 'DesignSystem', 'Shell' => 'Shell'] as $prefix => $directory) {
            $names = [];
            foreach (new Finder()->in(self::TEMPLATES . '/components/' . $directory)->depth(0) as $entry) {
                $names[] = $entry->isDir() ? $entry->getFilename() : $entry->getBasename('.html.twig');
            }
            foreach (array_unique($names) as $name) {
                yield sprintf('%s:%s', $prefix, $name) => [sprintf('%s:%s', $prefix, $name)];
            }
        }
    }

    #[DataProvider('galleryComponents')]
    public function testEveryComponentHasAnEntryOfTheGalleryInBothThemes(string $component): void
    {
        $page = $this->browser->request('GET', self::PAGE);

        foreach (['light', 'dark'] as $theme) {
            self::assertCount(1, $page->filter(sprintf('[data-test="theme-%s"] [data-gallery-components~="%s"]', $theme, $component)), sprintf('no entry of %s in the %s theme', $component, $theme));
        }
    }

    public function testTheContentsLinkEveryEntryOfTheGallery(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $ids = static fn(string $theme): array => $page->filter(sprintf('[data-test="theme-%s"] [data-gallery-components]', $theme))->each(static fn(Crawler $entry): string => (string) $entry->attr('id'));

        $light = $ids('light');
        self::assertCount(24, $light);
        self::assertSame(array_map(static fn(string $id): string => '#' . $id, $light), $page->filter('nav[data-test="gallery-contents"] a')->each(static fn(Crawler $link): string => (string) $link->attr('href')));
        self::assertSame(array_map(static fn(string $id): string => 'dark-' . substr($id, strlen('light-')), $light), $ids('dark'));
        $headings = $page->filter('[data-gallery-components]')->each(static fn(Crawler $entry): array => [(string) $entry->attr('id'), $entry->filter('h3')->count(), $entry->filter('h3 + p')->count()]);
        foreach ($headings as [$id, $heading, $states]) {
            self::assertSame(1, $heading, sprintf('%s has one heading', $id));
            self::assertSame(1, $states, sprintf('%s names its states after its heading', $id));
        }
    }

    public function testTheVariantsOfTheKitRenderTheirOwnClasses(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $light = $page->filter('[data-test="theme-light"]');

        self::assertStringContainsString('bg-primary', (string) $light->filter('button[data-variant="default"]')->attr('class'));
        $destructive = (string) $light->filter('button[data-variant="destructive"]')->attr('class');
        self::assertStringContainsString('text-destructive', $destructive);
        // The tints of ThemeContrastTest's pair "destructive text on its hovered tint".
        self::assertStringContainsString('hover:bg-destructive/15', $destructive);
        self::assertStringContainsString('dark:hover:bg-destructive/25', $destructive);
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

    public function testTheGalleryIsNotFoundInProduction(): void
    {
        $kernel = new Kernel('prod', false);
        // Production writes its log lines to the standard output; the 404 is a warning.
        $_SERVER['LOG_LEVEL'] = 'error';

        try {
            $response = $kernel->handle(Request::create(self::PAGE));

            self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
            self::assertStringNotContainsString('data-gallery-components', (string) $response->getContent());
        } finally {
            unset($_SERVER['LOG_LEVEL']);
            $kernel->shutdown();
        }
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
