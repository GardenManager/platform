<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Turbo;

use GardenManager\E2e\Environment;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\ProviderLogin;
use GardenManager\E2e\StoredTokens;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Console\ConsoleMessage;
use Playwright\Network\RequestInterface;
use Playwright\Page\PageInterface;

/**
 * A login that ended while a page of a tenant is open: the session of web is gone, or the provider refuses to refresh
 * its tokens. Whatever the page fetches next signs the whole page in again and returns to it.
 */
final class ExpiredLoginTest extends TenancyTestCase
{
    private const string SESSION_COOKIE = '__Host-gm_session';
    private const string EXPIRED = 'Your session expired, so you were signed in again. Changes you had not saved are lost.';
    private const string LIVE = 'document.querySelector("[data-controller~=live]")?.__component';

    /** @var list<string> the authorization requests that a script of the page fetched */
    private array $fetchedLogins = [];

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function fetches(): iterable
    {
        yield 'a frame after the session ended' => [false, false];
        yield 'a frame whose refresh is refused' => [false, true];
        yield 'an action of a Live Component after the session ended' => [true, false];
        yield 'an action of a Live Component whose refresh is refused' => [true, true];
    }

    #[DataProvider('fetches')]
    public function testAFetchEndsOnTheSignInPageOfTheProviderAndTheLoginReturnsToThePage(bool $live, bool $refused): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $path = sprintf('/t/%s/members?search=Robin', $tenant);
        $this->open($page, $path);
        $this->endLogin($page, $refused);
        self::forgetProvider($page);

        $page->evaluate($live ? sprintf('() => { %s.action("goTo", {cursor: ""}); }', self::LIVE) : self::loadFrames($tenant, 1));

        $page->waitForURL(Environment::provider('**'));
        ProviderLogin::signIn($page, $user);
        PageMark::waitForFullLoad($page, $path);
        $this->toast($page, self::EXPIRED);
        $this->expect($this->testId($page, 'members')->locator('tbody tr'))->toContainText('Robin Example');
        $this->assertNoLoginWasFetched($page);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function endings(): iterable
    {
        yield 'the session ended' => [false];
        yield 'the refresh is refused' => [true];
    }

    #[DataProvider('endings')]
    public function testSeveralFramesAtOnceSignThePageInOnce(bool $refused): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $path = sprintf('/t/%s/members?search=Robin', $tenant);
        $this->open($page, $path);
        $this->endLogin($page, $refused);

        $page->evaluate(self::loadFrames($tenant, 4));

        PageMark::waitForFullLoad($page, $path);
        $this->toast($page, self::EXPIRED);
        $this->assertNoLoginWasFetched($page);
    }

    #[DataProvider('endings')]
    public function testAVisitOfTurboDriveReturnsToTheOpenedPage(bool $refused): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $this->open($page, sprintf('/t/%s/members?search=Robin', $tenant));
        $this->endLogin($page, $refused);

        $response = $page->waitForResponse('**/settings', ['action' => sprintf('document.querySelector(\'a[href$="/t/%s/settings"]\').click()', $tenant)]);

        self::assertSame(401, $response->status());
        PageMark::waitForFullLoad($page, sprintf('/t/%s/settings', $tenant));
        $this->toast($page, self::EXPIRED);
        $this->assertNoLoginWasFetched($page);
    }

    #[DataProvider('endings')]
    public function testAFilterReturnsToItsResult(bool $refused): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $this->open($page, sprintf('/t/%s/members', $tenant));
        $this->endLogin($page, $refused);
        $form = $this->testId($page, 'member-search');
        $form->locator('input[name="search"]')->fill('Robin');

        $this->testId($form, 'search-submit')->click();

        PageMark::waitForFullLoad($page, sprintf('/t/%s/members?search=Robin', $tenant));
        $this->assertNoLoginWasFetched($page);
    }

    public function testThePrefetchOfALinkThatLeftThePageSignsNobodyIn(): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $this->open($page, sprintf('/t/%s/members', $tenant));
        $this->endLogin($page, false);
        // The link goes as soon as Turbo sent its prefetch.
        $page->evaluate('() => addEventListener("turbo:before-fetch-request", (event) => setTimeout(() => event.target.remove(), 0), {once: true})');

        $response = $page->waitForResponse('**/settings', ['action' => sprintf('document.querySelector(\'a[href$="/t/%s/settings"]\').dispatchEvent(new MouseEvent("mouseenter"))', $tenant)]);

        self::assertSame(401, $response->status());
        $page->waitForFunction('() => new Promise((resolve) => setTimeout(() => resolve(true), 500))');
        self::assertTrue(PageMark::isSet($page), 'the page stays');
        self::assertSame(0, $page->locator(sprintf('a[href$="/t/%s/settings"]', $tenant))->count(), 'the link is gone');
    }

    #[DataProvider('endings')]
    public function testThePrefetchOfALinkSignsNobodyInUntilTheClick(bool $refused): void
    {
        [$page, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $this->open($page, sprintf('/t/%s/members?search=Robin', $tenant));
        $this->endLogin($page, $refused);
        $link = sprintf('document.querySelector(\'a[href$="/t/%s/settings"]\')', $tenant);

        $response = $page->waitForResponse('**/settings', ['action' => $link . '.dispatchEvent(new MouseEvent("mouseenter"))']);

        self::assertSame(401, $response->status());
        $page->waitForFunction('() => new Promise((resolve) => setTimeout(() => resolve(true), 500))');
        self::assertTrue(PageMark::isSet($page), 'a prefetch does not leave the page');
        $page->evaluate(sprintf('() => { %s.click(); }', $link));
        PageMark::waitForFullLoad($page, sprintf('/t/%s/settings', $tenant));
        $this->assertNoLoginWasFetched($page);
    }

    private function open(PageInterface $page, string $path): void
    {
        $page->goto(Environment::app($path));
        $page->waitForFunction(sprintf('() => %s !== undefined', self::LIVE));
        PageMark::set($page);
        $this->fetchedLogins = [];
        $page->events()->onRequest(function (RequestInterface $request): void {
            if (str_starts_with($request->url(), Environment::provider()) && str_contains($request->url(), 'response_type=code') && !$request->isNavigationRequest()) {
                $this->fetchedLogins[] = $request->url();
            }
        });
    }

    /**
     * Replaces the session cookie with an id that web does not know, or lets the provider refuse the next refresh.
     */
    private function endLogin(PageInterface $page, bool $refused): void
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
        self::fail('The browser holds no session cookie.');
    }

    /**
     * Lets the cookies of the provider expire, so that it asks for the credentials again.
     */
    private static function forgetProvider(PageInterface $page): void
    {
        foreach ($page->context()->cookies([Environment::provider()]) as $cookie) {
            $page->context()->addCookies([['name' => $cookie['name'], 'value' => '', 'domain' => $cookie['domain'], 'path' => $cookie['path'], 'expires' => 1]]);
        }
    }

    /**
     * A script that adds $count Turbo Frames to the page, which load a page of the tenant that calls identity.
     */
    private static function loadFrames(string $tenant, int $count): string
    {
        return sprintf('() => { for (let i = 0; i < %d; i++) { const frame = document.createElement("turbo-frame"); frame.id = `e2e-${i}`; frame.src = `/t/%s/settings?frame=${i}`; document.body.append(frame); } }', $count, $tenant);
    }

    /**
     * No fetch() reached the provider, whose answers another origin may not read, and the console shows no CORS error.
     */
    private function assertNoLoginWasFetched(PageInterface $page): void
    {
        self::assertSame([], $this->fetchedLogins);
        $messages = array_map(static fn(ConsoleMessage $message): string => $message->text(), $page->consoleMessages(['filter' => 'all']));

        self::assertSame([], array_values(array_filter($messages, static fn(string $text): bool => str_contains($text, 'CORS') || str_contains($text, 'Access-Control-Allow-Origin'))));
    }
}
