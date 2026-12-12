<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Accessibility;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Page\PageInterface;

/**
 * The component gallery of web in development, in the light and the dark theme, which share one page.
 */
final class GalleryTest extends BrowserTestCase
{
    private const string PAGE = '/_components';

    public function testTheGalleryAnswersInDevelopmentWithoutViolations(): void
    {
        $page = $this->newPage();

        $response = $page->goto(Environment::app(self::PAGE));

        self::assertSame(200, $response?->status());
        $this->expect($page->locator('[data-test="theme-light"]:not(.dark)'))->toHaveCount(1);
        $this->expect($page->locator('section.dark[data-test="theme-dark"]'))->toHaveCount(1);
        self::assertSame([], Accessibility::violations($page));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function themes(): iterable
    {
        yield 'light' => ['light'];
        yield 'dark' => ['dark'];
    }

    #[DataProvider('themes')]
    public function testTheOverlaysAndTheToastsHaveNoViolations(string $theme): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        $section = $page->locator(sprintf('[data-test="theme-%s"]', $theme));
        $found = [];

        foreach (['dialog', 'sheet'] as $overlay) {
            $this->testId($section, $overlay . '-trigger')->click();
            $this->expect($section->locator(sprintf('[data-test="%s"] dialog[open]', $overlay)))->toBeVisible();
            $found[$overlay] = Accessibility::violations($page);
            $page->keyboard()->press('Escape');
            $this->expect($section->locator(sprintf('[data-test="%s"] dialog[open]', $overlay)))->toHaveCount(0);
        }

        $this->testId($section, 'dropdown-menu')->getByRole('button')->click();
        $this->expect($section->getByRole('menu'))->toBeVisible();
        $found['dropdown menu'] = Accessibility::violations($page);
        $page->keyboard()->press('Escape');

        foreach (['success', 'info', 'warning', 'error'] as $type) {
            $this->testId($section, 'toast-' . $type)->click();
        }
        $this->expect($section->locator('[data-slot="toast-viewport"] [data-slot="toast"]'))->toHaveCount(4);
        $found['toasts'] = Accessibility::violations($page);

        self::assertSame([], array_filter($found));
    }

    #[DataProvider('themes')]
    public function testEveryFocusableElementShowsWhereTheFocusIs(string $theme): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        $page->waitForLoadState('networkidle');
        $page->locator(sprintf('#theme-%s-title', $theme))->evaluate('(heading) => { heading.tabIndex = -1; heading.focus(); }');

        $focus = $this->tabThrough($page, sprintf('[data-test="theme-%s"]', $theme));

        self::assertSame([], $focus['unreached'], 'the Tab key reaches every control of the gallery');
        self::assertSame([], $focus['unmarked']);
    }

    /**
     * Presses Tab until the focus leaves $scope and compares the look of each element it reached, with and without
     * the focus: its visible outline, shadows and border, its background, colour and decoration. A shadow without a
     * length or with a transparent colour, such as a ring of 0 px, is not visible. Tab moves through the parts of a
     * date input without leaving it.
     *
     * @return array{unreached: list<string>, unmarked: list<string>}
     */
    private function tabThrough(PageInterface $page, string $scope): array
    {
        $page->evaluate(
            <<<'JS'
                () => {
                    const transparent = (colour) => colour === 'transparent' || /(?:,\s*0|\/\s*0)\)$/.test(colour);
                    const shadows = (value) => value === 'none' ? [] : value.split(/,(?![^(]*\))/).map((shadow) => shadow.trim()).filter((shadow) => {
                        const colour = shadow.match(/^[a-z]+\([^)]*\)|^[a-z]+/)?.[0] ?? '';

                        return !transparent(colour) && (shadow.slice(colour.length).match(/-?[\d.]+px/g) ?? []).some((length) => parseFloat(length) !== 0);
                    });
                    const look = (element) => {
                        const style = getComputedStyle(element);
                        const outline = style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0 ? `${style.outlineStyle} ${style.outlineWidth} ${style.outlineColor}` : 'none';
                        const border = parseFloat(style.borderTopWidth) > 0 && !transparent(style.borderTopColor) ? style.borderTopColor : 'none';

                        return [outline, shadows(style.boxShadow).join(', '), border, style.backgroundColor, style.color, style.textDecorationLine].join('|');
                    };
                    const settle = (element) => Promise.all(element.getAnimations()
                        .filter((animation) => Number.isFinite(animation.effect?.getComputedTiming().endTime))
                        .map((animation) => animation.finished.catch(() => null)));
                    const name = (element) => `${element.tagName.toLowerCase()}${element.id ? '#' + element.id : ''} "${(element.getAttribute('aria-label') ?? element.textContent ?? '').trim().slice(0, 40)}"`;
                    window.gmFocus = { look, settle, name, previous: null, reached: new Set(), unmarked: [] };
                }
                JS,
        );

        for ($presses = 0; $presses < 600; ++$presses) {
            $page->keyboard()->press('Tab');
            $inside = $page->evaluate(
                <<<'JS'
                    async (scope) => {
                        const focus = window.gmFocus;
                        const element = document.activeElement;
                        if (focus.previous && focus.previous.element === element) {
                            return true;
                        }
                        if (focus.previous) {
                            await focus.settle(focus.previous.element);
                            if (focus.look(focus.previous.element) === focus.previous.look) {
                                focus.unmarked.push(focus.name(focus.previous.element));
                            }
                            focus.previous = null;
                        }
                        if (!element || !element.closest(scope)) {
                            return false;
                        }
                        await focus.settle(element);
                        focus.previous = { element, look: focus.look(element) };
                        focus.reached.add(element);

                        return true;
                    }
                    JS,
                $scope,
            );
            if (true !== $inside) {
                break;
            }
        }

        $result = $page->evaluate(
            <<<'JS'
                (scope) => {
                    const focus = window.gmFocus;
                    const controls = [...document.querySelector(scope).querySelectorAll('a[href], button, input, select, textarea, [tabindex]')]
                        .filter((element) => !element.disabled && element.tabIndex >= 0 && !element.closest('[inert]') && element.checkVisibility());

                    return { unreached: controls.filter((element) => !focus.reached.has(element)).map(focus.name), unmarked: focus.unmarked };
                }
                JS,
            $scope,
        );
        self::assertIsArray($result);
        $names = static fn(mixed $names): array => is_array($names) ? array_values(array_map(static fn(mixed $name): string => is_string($name) ? $name : '?', $names)) : ['?'];

        return ['unreached' => $names($result['unreached'] ?? null), 'unmarked' => $names($result['unmarked'] ?? null)];
    }
}
