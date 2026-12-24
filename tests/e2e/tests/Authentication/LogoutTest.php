<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Authentication;

use GardenManager\E2e\Environment;
use GardenManager\E2e\ProviderLogin;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;

/**
 * The logout of the user menu: it ends the session of web and that of the provider, in every tab of the browser.
 */
final class LogoutTest extends TenancyTestCase
{
    public function testAfterALogoutAProtectedPageLeadsToTheLoginFormOfTheProvider(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);

        $this->signOut($page);

        $this->expect($page->getByRole('heading', ['name' => 'You are signed out']))->toBeVisible();
        $page->goto(Environment::app('/t/' . $tenant));
        $page->waitForURL(Environment::provider('/**'));
        $this->expect(ProviderLogin::form($page))->toBeVisible();
        self::assertStringNotContainsString('Robin Example', (string) $page->content());
    }

    public function testEveryOpenTabGoesToTheSignedOutPageAndBackDoesNotReturnToTheData(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $tab = $page->context()->newPage();
        $tab->goto(Environment::app(sprintf('/t/%s/members', $tenant)));
        $this->expect($this->testId($tab, 'members'))->toContainText('Robin Example');
        $entries = $page->evaluate('() => history.length');

        $this->signOut($page);

        $tab->waitForURL(Environment::app('/signed-out**'));
        $this->expect($this->testId($tab, 'signed-out'))->toBeVisible();
        self::assertStringNotContainsString('Robin Example', (string) $tab->content());

        // Back to the page of the tenant, which the browser may keep in its back-forward cache.
        $page->evaluate('(entries) => { history.go(entries - history.length); }', $entries);
        $page->waitForURL(Environment::provider('/**'));
        $this->expect(ProviderLogin::form($page))->toBeVisible();
    }

    public function testATabThatMissedTheLogoutDoesNotSignInAgain(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $tab = $page->context()->newPage();
        $tab->goto(Environment::app(sprintf('/t/%s/members', $tenant)));
        $tab->evaluate('() => { document.querySelector("[data-test=shell-header]").removeAttribute("data-controller"); }');
        $this->signOut($page);
        self::assertStringEndsWith('/members', $tab->url());

        $tab->evaluate('() => { window.Turbo.visit("/"); }');

        $tab->waitForURL(Environment::app('/signed-out**'));
    }
}
