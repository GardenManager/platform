<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\BrowserSecurity;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Http;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\PolicyReports;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Network\RouteInterface;

/**
 * The Content Security Policy of web in a browser that enforces it. BrowserTestCase fails every test of the suite whose
 * pages violate the policy; these walk what it could break and show that it blocks an injected script.
 */
final class ContentSecurityPolicyTest extends TenancyTestCase
{
    private const string DEMO = '/_components/turbo';

    public function testALoginAFrameALiveComponentAndALogoutViolateNothing(): void
    {
        [$page] = $this->signUp($this->newUser('Robin Example'));
        $page->goto(Environment::app(self::DEMO));
        PageMark::set($page);

        $frame = $page->locator('turbo-frame#design-system-turbo-plant');
        $this->testId($frame, 'rename')->click();
        $this->expect($frame->locator('input#plant_name_name'))->toHaveValue('Basil');

        $table = $this->testId($page, 'turbo-live');
        $table->getByRole('link', ['name' => 'Name', 'exact' => true])->click();
        $this->expect($table->locator('tbody tr')->first())->toContainText('Tomato');

        // Visits of Turbo Drive, whose answers bring other nonces than that of the document.
        $this->testId($page, 'drive-form')->click();
        $page->waitForURL(Environment::app('/_components/form'));
        $page->evaluate('() => { window.Turbo.visit("/"); }');
        $page->waitForURL(Environment::app('/'));
        $this->expect($this->testId($page, 'shell-header'))->toBeVisible();
        self::assertTrue(PageMark::isSet($page), 'Turbo kept the document with its first nonce');

        $this->signOut($page);
        $this->expect($this->testId($page, 'signed-out'))->toBeVisible();
    }

    public function testTheProgressBarOfASlowVisitKeepsItsStyleAtEveryVisit(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::DEMO));
        PageMark::set($page);
        $slow = static function (RouteInterface $route): void {
            usleep(900_000);
            $route->continue();
        };
        $page->route(Environment::app('/_components/form'), $slow);
        $page->route(Environment::app(self::DEMO), $slow);

        foreach (['/_components/form', self::DEMO, '/_components/form'] as $path) {
            $page->evaluate(
                <<<'JS'
                    (path) => {
                        window.gmProgressBar = null;
                        new MutationObserver((records, observer) => {
                            const bar = document.querySelector('.turbo-progress-bar');
                            if (bar) {
                                window.gmProgressBar = getComputedStyle(bar).position;
                                observer.disconnect();
                            }
                        }).observe(document.documentElement, { childList: true });
                        window.Turbo.visit(path);
                    }
                    JS,
                $path,
            );
            $page->waitForURL(Environment::app($path));
            self::assertSame('fixed', $page->evaluate('() => window.gmProgressBar'), 'the progress bar has its style');
        }
        self::assertTrue(PageMark::isSet($page));
    }

    public function testAnInjectedScriptWithoutTheNonceIsBlockedAndReported(): void
    {
        $this->expectPolicyViolation('Executing inline script violates');
        $this->expectPolicyViolation('Executing inline event handler violates');
        $this->expectPolicyViolation("Loading the script 'https://evil.example/injected.js' violates");
        $page = $this->newPage();
        $page->route(Environment::app(self::DEMO), static function (RouteInterface $route): void {
            $answer = Http::answer('GET', $route->request()->url());
            if (1 !== preg_match('/<script type="module" nonce="([^"]+)"/', $answer['body'], $match)) {
                throw new \RuntimeException('The page has no script with a nonce.');
            }
            $injected = <<<HTML
                <script>window.gmInjected = ['script'];</script>
                <img src="/_components" onerror="window.gmInjected = ['handler']">
                <script src="https://evil.example/injected.js"></script>
                <script nonce="{$match[1]}">window.gmTrusted = true;</script>
                </body>
                HTML;
            $route->fulfill([
                'headers' => ['Content-Type' => 'text/html', 'Content-Security-Policy' => $answer['headers']['content-security-policy'][0] ?? ''],
                'body' => str_replace('</body>', $injected, $answer['body']),
            ]);
        });
        $start = time();
        $reported = PolicyReports::countSince($start);

        $page->goto(Environment::app(self::DEMO));
        $page->waitForLoadState('networkidle');

        self::assertTrue($page->evaluate('() => window.gmTrusted === true'), 'a script with the nonce of the page runs');
        self::assertTrue($page->evaluate('() => window.gmInjected === undefined'), 'an injected script does not run');
        Arrival::await(
            static fn(): ?bool => PolicyReports::countSince($start) >= $reported + 3 ? true : null,
            static fn(int $seconds): string => sprintf('The browser did not report the three injected scripts to web within %d s.', $seconds),
        );
    }

    public function testAViolationOfADocumentThatThePageLeftIsFoundToo(): void
    {
        $this->expectPolicyViolation('Executing inline script violates');
        $page = $this->newPage();
        $page->goto(Environment::app(self::DEMO));
        $page->evaluate('() => { const script = document.createElement("script"); script.textContent = "window.gmInjected = true;"; document.body.append(script); }');

        $page->goto(Environment::app('/_components/form'));
        $page->goto(Environment::app('/_components'));
    }

    public function testATabThatClosedItselfIsLeftOut(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::DEMO));
        $page->context()->waitForPopup(static function () use ($page): void {
            $page->evaluate('() => { window.gmTab = window.open("/_components"); }');
        });

        $page->evaluate('() => { window.gmTab.close(); }');

        self::assertTrue($page->evaluate('() => window.gmTab.closed'));
    }
}
