<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Page\PageInterface;

/**
 * Ends the login of a page behind its back, as time or the provider does.
 */
final class ExpiredLogin
{
    private const string SESSION_COOKIE = '__Host-gm_session';

    /**
     * Replaces the session cookie with an id that web does not know, or lets the provider refuse the next refresh of the
     * tokens of the session.
     */
    public static function end(PageInterface $page, bool $refused): void
    {
        if (!$refused) {
            $page->context()->addCookies([['name' => self::SESSION_COOKIE, 'value' => bin2hex(random_bytes(16)), 'url' => Environment::app(), 'secure' => true, 'httpOnly' => true, 'sameSite' => 'Lax']]);

            return;
        }
        foreach ($page->context()->cookies([Environment::app()]) as $cookie) {
            if (self::SESSION_COOKIE === $cookie['name']) {
                StoredTokens::refuseRefresh($cookie['value']);

                return;
            }
        }
        throw new \RuntimeException('The browser holds no session cookie.');
    }

    /**
     * Lets the cookies of the provider expire, so that it asks for the credentials again.
     */
    public static function forgetProvider(PageInterface $page): void
    {
        foreach ($page->context()->cookies([Environment::provider()]) as $cookie) {
            $page->context()->addCookies([['name' => $cookie['name'], 'value' => '', 'domain' => $cookie['domain'], 'path' => $cookie['path'], 'expires' => 1]]);
        }
    }
}
