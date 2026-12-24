<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Turbo;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\TestUser;
use Playwright\Network\RouteInterface;
use Playwright\Page\PageInterface;

final class SessionExpiryTest extends BrowserTestCase
{
    private const string PAGE = '/_components/turbo';
    private const string TABLE = '/_components/turbo/table';
    private const string SESSION_COOKIE = '__Host-gm_session';
    private const string SESSION_LINK = 'turbo-frame#design-system-turbo-session [data-test="session-load"]';
    private const string SORT_BY_NAME = '[data-test="turbo-table"] a[data-live-column-param="name"]';
    private const string SORT_BY_PLANTED_ON = '[data-test="turbo-table"] a[data-live-column-param="plantedOn"]';
    private const string FORM = '/_components/form';
    /** Dispatches the pageshow of a page that the back-forward cache restores. */
    private const string RESTORED = '() => dispatchEvent(new PageTransitionEvent("pageshow", {persisted: true}))';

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
        $page->goto(Environment::app(self::TABLE . '?sort=-name'));
        $table = $this->testId($page, 'turbo-table');
        $this->expect($table->locator('tbody tr')->first())->toContainText('Tomato');
        self::waitForLive($page);
        PageMark::set($page);
        self::recordInSession($page, 'gmE2eLiveError', 'new MutationObserver(() => document.getElementById("live-component-error") && record()).observe(document.body, {childList: true})');
        $this->expireSession($page);
        // Turbo prefetches the link under the pointer 100 ms after the pointer enters it, and again once the table,
        // which hides while Live loads, shows again.
        $table->getByRole('link', ['name' => 'Name', 'exact' => true])->hover();
        $page->waitForFunction('(url) => performance.getEntriesByType("resource").some((entry) => entry.name === url)', Environment::app(self::TABLE . '?sort=name'));

        $response = $page->waitForResponse('**/_live/**', ['action' => self::click(self::SORT_BY_PLANTED_ON)]);

        self::assertSame(401, $response->status());
        self::assertSame('1', $response->headerValue('Login-Required'));
        PageMark::waitForFullLoad($page, self::TABLE . '?sort=-name');
        self::assertNull(self::recorded($page, 'gmE2eLiveError'), 'Live showed no error dialog before the page left');
        self::assertSame([], self::sentWhileLeaving($page, self::TABLE . '?sort=-name'), 'the page sent nothing but its login once it left for it');
        $table = $this->testId($page, 'turbo-table');
        $this->expect($table->locator('tbody tr')->first())->toContainText('Tomato');
        $table->getByRole('link', ['name' => 'Planted on', 'exact' => true])->click();
        $this->expect($table->locator('tbody tr')->first())->toContainText('Rhubarb');
    }

    public function testASecondLoginRequiredWhileThePageLeavesStartsNoSecondLogin(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::TABLE));
        self::waitForLive($page);
        PageMark::set($page);
        $this->expireSession($page);

        // Live queues the second sort behind the first and sends it once the first answered 401.
        $page->waitForResponse('**/_live/**', ['action' => sprintf('%s; setTimeout(() => %s, 0)', self::click(self::SORT_BY_PLANTED_ON), self::click(self::SORT_BY_NAME))]);

        PageMark::waitForFullLoad($page, self::TABLE);
        self::assertCount(2, array_filter($page->requests(), static fn($request) => str_starts_with($request->url(), Environment::app('/_live/'))), 'Live sent both sorts');
        self::assertSame(1, self::loginsReturningTo($page, self::TABLE), 'the page signed in once');
    }

    public function testAPageThatLeavesForALoginHoldsTheRequestsOfTurbo(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);
        // As the page leaves, it asks for the frame again, as a part of the page that loads meanwhile would.
        $page->evaluate(sprintf('() => addEventListener("beforeunload", () => document.querySelector(%s).click(), {once: true})', json_encode(self::SESSION_LINK, JSON_THROW_ON_ERROR)));
        $this->expireSession($page);

        $page->waitForResponse('**' . self::PAGE . '/session', ['action' => self::click(self::SESSION_LINK)]);

        PageMark::waitForFullLoad($page, self::PAGE);
        self::assertSame([], self::sentWhileLeaving($page, self::PAGE), 'the page sent nothing but its login once it left for it');
        $frame = $page->locator('turbo-frame#design-system-turbo-session');
        $this->testId($frame, 'session-load')->click();
        $this->expect($this->testId($frame, 'session-loaded'))->toHaveExactText('Loaded for ' . TestUser::Alice->displayName());
    }

    public function testAPageThatTheBrowserShowsAgainAfterItLeftForALoginLoadsAgain(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);
        $page->evaluate(self::RESTORED);
        $page->waitForFunction('() => new Promise((resolve) => setTimeout(() => resolve(true), 500))');
        self::assertTrue(PageMark::isSet($page), 'a page that did not leave for a login stays when the browser shows it again');
        $this->stayAfterLeavingForALogin($page);

        $page->evaluate(self::RESTORED);

        PageMark::waitForFullLoad($page, self::PAGE);
    }

    public function testAVisitOfTurboFromAPageThatLeftForALoginIsAFullVisit(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);
        $this->stayAfterLeavingForALogin($page);

        $this->testId($page, 'drive-form')->click();

        PageMark::waitForFullLoad($page, self::FORM);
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

    /**
     * Expires the session and lets the frame of the session send the page to a login whose empty answer keeps the
     * page, as a login that the user stops does.
     */
    private function stayAfterLeavingForALogin(PageInterface $page): void
    {
        $page->route(Environment::app('/login?*'), static fn(RouteInterface $route) => $route->fulfill(['status' => 204]));
        $this->expireSession($page);
        $page->waitForResponse(Environment::app('/login?*'), ['action' => self::click(self::SESSION_LINK)]);
        self::assertTrue(PageMark::isSet($page), 'the page stayed');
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
     * The URLs of the requests that $page sent from its first visit of the login that returns to $path up to its last
     * navigation, the one that loaded it again, but those of the navigations of the login.
     *
     * @return list<string>
     */
    private static function sentWhileLeaving(PageInterface $page, string $path): array
    {
        $requests = array_values($page->requests());
        $login = Environment::app('/login?target=' . rawurlencode($path) . '&expired=1');
        $first = null;
        $last = null;
        foreach ($requests as $index => $request) {
            if (null === $first && $login === $request->url()) {
                $first = $index;
            }
            if ($request->isNavigationRequest()) {
                $last = $index;
            }
        }
        if (null === $first || null === $last) {
            self::fail(sprintf('The page did not leave for a login that returns to %s, or the visit of that login is not among the last 100 requests, which are all that Playwright keeps.', $path));
        }
        $sent = [];
        foreach (array_slice($requests, $first, $last - $first) as $request) {
            if (!$request->isNavigationRequest()) {
                $sent[] = $request->url();
            }
        }

        return $sent;
    }

    /**
     * How many visits of the login that returns to $path $page made.
     */
    private static function loginsReturningTo(PageInterface $page, string $path): int
    {
        $login = Environment::app('/login?target=' . rawurlencode($path) . '&expired=1');

        return count(array_filter($page->requests(), static fn($request) => $login === $request->url()));
    }

    /**
     * Waits until the Live Component of the table is connected, which a script's click needs.
     */
    private static function waitForLive(PageInterface $page): void
    {
        $page->waitForFunction('(selector) => document.querySelector(selector)?.closest("[data-controller~=live]")?.__component !== undefined', self::SORT_BY_PLANTED_ON);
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
