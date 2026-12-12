<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Shell;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Page\PageInterface;

/**
 * Every toast of the shell enters the live region of the toaster after the page has loaded, so that a screen reader
 * announces it: the toasts of the flash messages after a redirect, on a full page load and on a visit of Turbo Drive,
 * as the toast of a Turbo Stream does.
 */
final class ToastsTest extends BrowserTestCase
{
    private const string PAGE = '/_components/shell';

    /**
     * Records, from the start of each document, every toast added to a live region of a toaster: its type, its role,
     * whether the page had loaded and whether the region was the one of the last load.
     */
    private const string RECORDER = <<<'JS'
        (() => {
            window.gmToasts = [];
            window.gmLoaded = false;
            const viewport = () => document.querySelector('#shell-toaster [data-slot="toast-viewport"]');
            const loaded = () => {
                window.gmLoaded = true;
                window.gmRegion = viewport();
                window.gmRegionAtLoad = window.gmRegion ? window.gmRegion.children.length : -1;
            };
            window.addEventListener('load', loaded);
            document.addEventListener('turbo:before-render', () => { window.gmLoaded = false; });
            document.addEventListener('turbo:load', () => { if (document.readyState === 'complete') loaded(); });
            new MutationObserver((records) => {
                for (const record of records) {
                    for (const node of record.addedNodes) {
                        if (node.nodeType !== Node.ELEMENT_NODE) continue;
                        const toasts = node.matches('[data-slot="toast"]') ? [node] : [...node.querySelectorAll('[data-slot="toast"]')];
                        for (const toast of toasts) {
                            const region = toast.closest('[data-slot="toast-viewport"]');
                            if (!region) continue;
                            window.gmToasts.push({
                                type: toast.dataset.type,
                                role: toast.getAttribute('role'),
                                afterLoad: window.gmLoaded,
                                sameRegion: region === window.gmRegion,
                                regionLive: region.getAttribute('aria-live'),
                            });
                        }
                    }
                }
            }).observe(document, { childList: true, subtree: true });
        })();
        JS;

    /**
     * @return iterable<string, array{bool}>
     */
    public static function redirects(): iterable
    {
        yield 'full page load' => [false];
        yield 'visit of Turbo Drive' => [true];
    }

    #[DataProvider('redirects')]
    public function testTheToastsOfTheFlashMessagesEnterTheLiveRegionAfterTheLoad(bool $turbo): void
    {
        $page = $this->newPage();
        $page->addInitScript(self::RECORDER);
        $page->goto(Environment::app(self::PAGE));
        $page->waitForFunction('() => window.gmLoaded === true');

        $page->evaluate('(turbo) => { const form = document.querySelector(\'[data-test="flash"]\'); if (!turbo) form.dataset.turbo = "false"; form.requestSubmit(); }', $turbo);
        $page->waitForFunction('() => window.gmToasts.length >= 4');

        self::assertSame([
            ['type' => 'error', 'role' => 'alert', 'afterLoad' => true, 'sameRegion' => true, 'regionLive' => 'polite'],
            ['type' => 'warning', 'role' => null, 'afterLoad' => true, 'sameRegion' => true, 'regionLive' => 'polite'],
            ['type' => 'info', 'role' => null, 'afterLoad' => true, 'sameRegion' => true, 'regionLive' => 'polite'],
            ['type' => 'success', 'role' => null, 'afterLoad' => true, 'sameRegion' => true, 'regionLive' => 'polite'],
        ], $this->toasts($page));
        self::assertSame(0, $page->evaluate('() => window.gmRegionAtLoad'), 'the region was empty when the page loaded');
        $this->expect($page->locator('template[data-test="flash-toasts"]'))->toHaveCount(0);
    }

    public function testTheToasterKeepsItsLiveRegionAcrossAVisitOfTurboDrive(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        $page->waitForFunction('() => document.readyState === "complete"');
        $page->evaluate('() => { window.gmRegionBefore = document.querySelector(\'#shell-toaster [data-slot="toast-viewport"]\'); }');

        $this->testId($page, 'flash')->getByRole('button')->click();
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toHaveCount(4);

        self::assertTrue($page->evaluate('() => document.querySelector(\'#shell-toaster [data-slot="toast-viewport"]\') === window.gmRegionBefore'));
    }

    public function testTheToastOfATurboStreamEntersTheLiveRegionAfterTheLoad(): void
    {
        $page = $this->newPage();
        $page->addInitScript(self::RECORDER);
        $page->goto(Environment::app(self::PAGE));
        $page->waitForFunction('() => window.gmLoaded === true');

        $this->testId($page, 'stream')->getByRole('button')->click();
        $page->waitForFunction('() => window.gmToasts.length >= 1');

        self::assertSame([['type' => 'info', 'role' => null, 'afterLoad' => true, 'sameRegion' => true, 'regionLive' => 'polite']], $this->toasts($page));
        self::assertSame(0, $page->evaluate('() => window.gmRegionAtLoad'));
    }

    /**
     * @return list<mixed>
     */
    private function toasts(PageInterface $page): array
    {
        $toasts = $page->evaluate('() => window.gmToasts');
        self::assertIsArray($toasts);

        return array_values($toasts);
    }
}
