<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Turbo;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\TestUser;

final class SessionExpiryTest extends BrowserTestCase
{
    private const string PAGE = '/_components/turbo';
    private const string SESSION_COOKIE = '__Host-gm_session';

    public function testAnExpiredSessionInsideAFrameSignsInTheWholePageAgain(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::PAGE));
        $frame = $page->locator('turbo-frame#design-system-turbo-session');
        $this->testId($frame, 'session-load')->click();
        $this->expect($this->testId($frame, 'session-loaded'))->toHaveExactText('Loaded for ' . TestUser::Alice->displayName());
        PageMark::set($page);

        // A session id that web does not know is what an expired session looks like to web.
        $expired = bin2hex(random_bytes(16));
        $page->context()->addCookies([['name' => self::SESSION_COOKIE, 'value' => $expired, 'url' => Environment::app(), 'secure' => true, 'httpOnly' => true, 'sameSite' => 'Lax']]);
        $response = $page->waitForResponse('**' . self::PAGE . '/session', [
            'action' => 'document.querySelector(\'turbo-frame#design-system-turbo-session [data-test="session-load"]\').click()',
        ]);

        self::assertSame(401, $response->status());
        self::assertSame('1', $response->headerValue('Login-Required'));
        self::assertNull($response->headerValue('Location'));
        PageMark::waitForFullLoad($page, self::PAGE);
        self::assertSame(Environment::app(self::PAGE), $page->url(), 'the login returns to the page, not to the URL of the frame');
        self::assertNotSame($expired, $this->sessionCookie($page->context()->cookies([Environment::app()])));
        $frame = $page->locator('turbo-frame#design-system-turbo-session');
        $this->testId($frame, 'session-load')->click();
        $this->expect($this->testId($frame, 'session-loaded'))->toHaveExactText('Loaded for ' . TestUser::Alice->displayName());
    }

    /**
     * @param array<array-key, mixed> $cookies
     */
    private function sessionCookie(array $cookies): ?string
    {
        foreach ($cookies as $cookie) {
            if (is_array($cookie) && self::SESSION_COOKIE === ($cookie['name'] ?? null) && is_string($cookie['value'] ?? null)) {
                return $cookie['value'];
            }
        }

        return null;
    }
}
