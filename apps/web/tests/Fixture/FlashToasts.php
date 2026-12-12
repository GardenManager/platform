<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Symfony\Component\DomCrawler\Crawler;

/**
 * The toasts of the flash messages that a page of the app shell renders into a template, from which the browser moves
 * them into the toaster once the page has loaded.
 */
final class FlashToasts
{
    public static function of(Crawler $page): Crawler
    {
        $template = $page->filter('template[data-test="flash-toasts"]');

        return new Crawler(0 === $template->count() ? null : $template->html())->filter('[data-slot="toast"]');
    }

    /**
     * @return list<array{string, string}> the type and the title of each toast, in the order of the page
     */
    public static function typesAndTitles(Crawler $page): array
    {
        return self::of($page)->each(static fn(Crawler $toast): array => [(string) $toast->attr('data-type'), $toast->filter('[data-slot="toast-title"]')->text()]);
    }
}
