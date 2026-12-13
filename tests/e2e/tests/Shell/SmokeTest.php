<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Shell;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\TestUser;

final class SmokeTest extends BrowserTestCase
{
    public function testSignsInThroughTheProviderAndLandsInTheAppShell(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());
        self::assertStringStartsWith(Environment::provider(), $page->url(), 'web sends a visitor to the sign-in page of the provider');

        $this->signIn($page, TestUser::Alice);

        self::assertMatchesRegularExpression('#^' . preg_quote(Environment::app(), '#') . '(t/[0-9A-HJKMNP-TV-Z]{26})?$#', $page->url(), 'the landing page or the tenant the login entered');
        $this->expect($this->testId($page, 'shell-sidebar'))->toBeVisible();
        $this->expect($this->testId($page, 'navigation'))->toBeVisible();
        $this->expect($this->testId($page, 'shell-header'))->toBeVisible();
        $this->expect($this->testId($page, 'user-name'))->toHaveExactText(TestUser::Alice->displayName());

        $this->testId($page, 'user-menu-trigger')->click();
        $menu = $page->getByRole('menu');
        $this->expect($menu)->toBeVisible();
        $this->expect($menu)->toContainText(TestUser::Alice->displayName());
    }
}
