<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Page\PageInterface;

/**
 * A mark in the window of a page that only a full page load removes: Turbo Drive, Turbo Frames, Turbo Streams and Live
 * Components keep it.
 */
final class PageMark
{
    public static function set(PageInterface $page): void
    {
        $page->evaluate('() => { window.gmE2eMark = true; }');
    }

    public static function isSet(PageInterface $page): bool
    {
        return true === $page->evaluate('() => window.gmE2eMark === true');
    }

    /**
     * Waits until a full page load of $path in web replaced the marked page.
     */
    public static function waitForFullLoad(PageInterface $page, string $path): void
    {
        $page->waitForFunction(
            '(path) => window.gmE2eMark === undefined && location.origin + location.pathname + location.search === path && document.readyState === "complete"',
            Environment::app($path),
        );
    }
}
