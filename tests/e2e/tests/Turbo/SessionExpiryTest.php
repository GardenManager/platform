<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Turbo;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\TestUser;
use Playwright\Page\PageInterface;

final class SessionExpiryTest extends BrowserTestCase
{
    private const string PAGE = '/_components/turbo';
    private const string TABLE = '/_components/turbo/table';
    private const string SESSION_COOKIE = '__Host-gm_session';
    private const string SESSION_LINK = 'turbo-frame#design-system-turbo-session [data-test="session-load"]';

    public function testAnExpiredSessionInsideAFrameSignsInTheWholePageAgain(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::PAGE));
        $frame = $page->locator('turbo-frame#design-system-turbo-session');
        $this->testId($frame, 'session-load')->click();
        $this->expect($this->testId($frame, 'session-loaded'))->toHaveExactText('Loaded for ' . TestUser::Alice->displayName());
        PageMark::set($page);
        $expired = $this->expireSession($page);

        $response = $page->waitForResponse('**' . self::PAGE . '/session', ['action' => self::click(self::SESSION_LINK)]);

        self::assertSame(401, $response->status());
        self::assertSame('1', $response->headerValue('Login-Required'));
        self::assertNull($response->headerValue('Location'));
        PageMark::waitForFullLoad($page, self::PAGE);
        self::assertSame(Environment::app(self::PAGE), $page->url(), 'the login returns to the page, not to the URL of the frame');
        self::assertNotSame($expired, $this->sessionCookie($page));
        $frame = $page->locator('turbo-frame#design-system-turbo-session');
        $this->testId($frame, 'session-load')->click();
        $this->expect($this->testId($frame, 'session-loaded'))->toHaveExactText('Loaded for ' . TestUser::Alice->displayName());
    }

    public function testHoveringALinkOfAFrameWithoutALoginKeepsThePageAndAClickSignsIn(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);
        self::recordInSession($page, 'gmE2eLeaving', 'addEventListener("beforeunload", record)');

        // Turbo prefetches a link 100 ms after the pointer enters it.
        $prefetch = $page->waitForResponse('**' . self::PAGE . '/session', [
            'action' => sprintf('document.querySelector(%s).dispatchEvent(new MouseEvent("mouseenter"))', json_encode(self::SESSION_LINK, JSON_THROW_ON_ERROR)),
        ]);
        self::assertSame(401, $prefetch->status());
        self::assertSame('1', $prefetch->headerValue('Login-Required'));
        $page->waitForFunction('() => new Promise((resolve) => setTimeout(() => resolve(true), 500))');

        self::assertNull(self::recorded($page, 'gmE2eLeaving'), 'a prefetch does not start a navigation');
        self::assertTrue(PageMark::isSet($page));
        self::assertSame(Environment::app(self::PAGE), $page->url());

        $page->locator(self::SESSION_LINK)->click();
        $page->waitForURL(Environment::provider('**'));
    }

    public function testAnExpiredSessionInALiveComponentSignsInTheWholePageAgain(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::TABLE));
        $table = $this->testId($page, 'turbo-table');
        $table->getByRole('link', ['name' => 'Name', 'exact' => true])->click();
        $this->expect($table->locator('tbody tr')->first())->toContainText('Tomato');
        $page->waitForURL(Environment::app(self::TABLE . '?sort=-name'));
        PageMark::set($page);
        self::recordInSession($page, 'gmE2eLiveError', 'new MutationObserver(() => document.getElementById("live-component-error") && record()).observe(document.body, {childList: true})');
        $this->expireSession($page);

        $response = $page->waitForResponse('**/_live/**', ['action' => self::click('[data-test="turbo-table"] a[data-live-column-param="plantedOn"]')]);

        self::assertSame(401, $response->status());
        self::assertSame('1', $response->headerValue('Login-Required'));
        PageMark::waitForFullLoad($page, self::TABLE . '?sort=-name');
        self::assertNull(self::recorded($page, 'gmE2eLiveError'), 'Live showed no error dialog before the page left');
        $table = $this->testId($page, 'turbo-table');
        $this->expect($table->locator('tbody tr')->first())->toContainText('Tomato');
        $table->getByRole('link', ['name' => 'Planted on', 'exact' => true])->click();
        $this->expect($table->locator('tbody tr')->first())->toContainText('Rhubarb');
    }

    /**
     * Replaces the session cookie with an id that web does not know, which is what an expired session looks like to
     * web, and returns that id.
     */
    private function expireSession(PageInterface $page): string
    {
        $expired = bin2hex(random_bytes(16));
        $page->context()->addCookies([['name' => self::SESSION_COOKIE, 'value' => $expired, 'url' => Environment::app(), 'secure' => true, 'httpOnly' => true, 'sameSite' => 'Lax']]);

        return $expired;
    }

    private function sessionCookie(PageInterface $page): ?string
    {
        foreach ($page->context()->cookies([Environment::app()]) as $cookie) {
            if (self::SESSION_COOKIE === $cookie['name']) {
                return $cookie['value'];
            }
        }

        return null;
    }

    /**
     * Runs $listen in the page with a function `record` that writes $key to the session storage of the tab, which
     * outlasts the navigations of a login.
     */
    private static function recordInSession(PageInterface $page, string $key, string $listen): void
    {
        $page->evaluate(sprintf('() => { const record = () => sessionStorage.setItem(%s, "1"); %s; }', json_encode($key, JSON_THROW_ON_ERROR), $listen));
    }

    private static function recorded(PageInterface $page, string $key): ?string
    {
        $value = $page->evaluate(sprintf('() => sessionStorage.getItem(%s)', json_encode($key, JSON_THROW_ON_ERROR)));

        return is_string($value) ? $value : null;
    }

    /**
     * A script that clicks the element of $selector, for an action of waitForResponse().
     */
    private static function click(string $selector): string
    {
        return sprintf('document.querySelector(%s).click()', json_encode($selector, JSON_THROW_ON_ERROR));
    }
}
