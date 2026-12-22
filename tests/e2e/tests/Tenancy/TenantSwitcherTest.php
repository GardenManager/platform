<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;

/**
 * A user with two tenants switches between them in the app shell.
 */
final class TenantSwitcherTest extends TenancyTestCase
{
    public function testTheUrlAndTheShownTenantChangeWithTheChosenTenant(): void
    {
        [$page, $personal] = $this->signUp($this->newUser('Sam Example'));
        $allotments = $this->createTenant($page, 'Riverside Allotments', 'Allotment East');

        foreach ([[$personal, 'Sam Example'], [$allotments, 'Allotment East'], [$personal, 'Sam Example']] as [$tenant, $name]) {
            $this->testId($page, 'tenant-switcher-trigger')->click();
            $menu = $this->testId($page, 'tenant-switcher')->getByRole('menu');
            $this->expect($menu)->toBeVisible();
            $menu->getByRole('menuitem', ['name' => $name])->click();

            $page->waitForURL(Environment::app('/t/' . $tenant));
            $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText($name);
            $this->expect($this->testId($page, 'current-tenant'))->toHaveExactText($name);
            // Turbo shows the cached page first and replaces it once the page itself arrives, an open menu included.
            $this->expect($page->locator('html[data-turbo-preview]'))->toHaveCount(0);
        }

        $this->testId($page, 'tenant-switcher-trigger')->click();
        $this->expect($this->testId($page, 'tenant-switcher')->getByRole('menu'))->toBeVisible();
        self::assertSame([], Accessibility::violations($page));
    }

    public function testATenantOfAnotherUserLeadsToTheLandingPageWithANotice(): void
    {
        [, $foreign] = $this->signUp($this->newUser('Kim Example'));
        [$page] = $this->signUp($this->newUser('Lee Example'));

        $page->goto(Environment::app('/t/' . $foreign));

        $page->waitForURL(Environment::app('/'));
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toContainText('That tenant is not available to you.');
        $this->expect($this->testId($page, 'tenant-link'))->toHaveExactText('Lee Example');
    }
}
