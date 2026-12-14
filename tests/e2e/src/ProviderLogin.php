<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Page\PageInterface;

/**
 * Signs a user in on the sign-in page of the development OIDC provider, Authentik's default authentication flow: with
 * ProviderUsers, the only provider-specific code of the suite.
 */
final class ProviderLogin
{
    /** Answers 200 once the provider is up. */
    public const string HEALTH_PATH = '/-/health/live/';

    public static function signIn(PageInterface $page, User $user): void
    {
        $page->waitForURL(Environment::provider('/**'));
        $page->locator('ak-stage-identification input[name="uidField"]')->fill($user->username());
        $page->locator('ak-stage-identification button[type="submit"]')->click();
        $page->locator('ak-stage-password input[name="password"]')->fill($user->password());
        $page->locator('ak-stage-password button[type="submit"]')->click();
    }
}
