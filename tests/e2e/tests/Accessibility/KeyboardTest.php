<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Accessibility;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Page\PageInterface;

/**
 * The app shell and the overlays of the gallery with the keyboard alone.
 */
final class KeyboardTest extends BrowserTestCase
{
    private const string SHELL = '/_components/shell';

    /**
     * The part of the shell the focused element belongs to.
     */
    private const string REGION = <<<'JS'
        () => {
            const element = document.activeElement;
            if (!element || element === document.body) {
                return 'none';
            }
            if (element.matches('[data-test="skip-link"]')) {
                return 'skip link';
            }
            if (element.closest('[data-test="navigation"]')) {
                return 'navigation';
            }
            if (element.closest('[data-test="shell-header"]')) {
                return 'header';
            }
            if (element.closest('[data-test="shell-main"]')) {
                return 'content';
            }

            return `other: ${element.outerHTML.slice(0, 120)}`;
        }
        JS;

    public function testTabReachesTheSkipLinkThenTheNavigationTheHeaderAndTheContent(): void
    {
        $page = $this->newPage();
        $page->setViewportSize(1280, 800);
        $page->goto(Environment::app(self::SHELL));

        $regions = [];
        for ($presses = 0; $presses < 40; ++$presses) {
            $page->keyboard()->press('Tab');
            $region = $page->evaluate(self::REGION);
            if ('none' === $region) {
                break;
            }
            if ($region !== end($regions)) {
                $regions[] = $region;
            }
        }

        self::assertSame(['skip link', 'navigation', 'header', 'content'], $regions);
    }

    public function testTheSkipLinkShowsWhenFocusedAndMovesTheFocusToTheContent(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::SHELL));
        $skipLink = $this->testId($page, 'skip-link');

        $page->keyboard()->press('Tab');

        $this->expect($skipLink)->toBeFocused();
        $this->expect($skipLink)->toBeVisible();
        $box = $skipLink->boundingBox();
        self::assertNotNull($box);
        self::assertGreaterThan(40, $box['width']);
        self::assertGreaterThan(16, $box['height']);

        $page->keyboard()->press('Enter');

        $this->expect($this->testId($page, 'shell-main'))->toBeFocused();
        $page->keyboard()->press('Tab');
        self::assertSame('content', $page->evaluate(self::REGION));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function overlays(): iterable
    {
        foreach (['light', 'dark'] as $theme) {
            yield sprintf('dialog, %s', $theme) => ['dialog', $theme];
            yield sprintf('sheet, %s', $theme) => ['sheet', $theme];
        }
    }

    #[DataProvider('overlays')]
    public function testClosingAnOverlayReturnsTheFocusToItsTrigger(string $overlay, string $theme): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app('/_components'));
        $section = $page->locator(sprintf('[data-test="theme-%s"]', $theme));
        $trigger = $this->testId($section, $overlay . '-trigger');
        $open = $section->locator(sprintf('[data-test="%s"] dialog[open]', $overlay));

        $trigger->focus();
        $page->keyboard()->press('Enter');
        $this->expect($open)->toBeVisible();
        self::assertTrue($open->evaluate('(dialog) => dialog.contains(document.activeElement)'), 'the focus moves into the open overlay');
        $page->keyboard()->press('Escape');
        $this->expect($open)->toHaveCount(0);
        $this->expect($trigger)->toBeFocused();

        $page->keyboard()->press('Enter');
        $this->expect($open)->toBeVisible();
        $close = $open->locator('[data-slot$="-footer"]')->getByRole('button')->first();
        $close->focus();
        $page->keyboard()->press('Enter');
        $this->expect($open)->toHaveCount(0);
        $this->expect($trigger)->toBeFocused();
    }

    public function testTheMobileDrawerKeepsTheFocusAndReturnsItToItsTrigger(): void
    {
        $page = $this->newPage();
        $page->setViewportSize(375, 800);
        $page->goto(Environment::app(self::SHELL));
        $trigger = $this->testId($page, 'sidebar-trigger');
        $drawer = $page->locator('dialog[open]:has([data-test="navigation"])');

        $trigger->focus();
        $page->keyboard()->press('Enter');
        $this->expect($drawer)->toBeVisible();

        $outside = [];
        for ($presses = 0; $presses < 12; ++$presses) {
            $focused = $this->focusedOutside($page, 'dialog[open]');
            if (null !== $focused) {
                $outside[] = $focused;
            }
            $page->keyboard()->press('Tab');
        }
        self::assertSame([], $outside, 'the focus stays inside the open drawer');

        $page->keyboard()->press('Escape');
        $this->expect($drawer)->toHaveCount(0);
        $this->expect($trigger)->toBeFocused();
    }

    /**
     * The focused element when it is neither inside $container nor the page itself, which it is while the browser
     * holds the focus.
     */
    private function focusedOutside(PageInterface $page, string $container): ?string
    {
        $focused = $page->evaluate(
            '(container) => { const element = document.activeElement; return !element || element === document.body || element.closest(container) ? null : element.outerHTML.slice(0, 120); }',
            $container,
        );

        return is_string($focused) ? $focused : null;
    }
}
