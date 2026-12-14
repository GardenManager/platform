<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;

/**
 * The first login of a new user in a self sign-up cell.
 */
final class OnboardingTest extends TenancyTestCase
{
    public function testANewUserSignsUpAtTheFirstLoginAndLandsInTheirNewTenant(): void
    {
        $user = $this->newUser('Robin Example');

        [$page] = $this->signUp($user);

        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText('Robin Example');
        $this->expect($this->testId($page, 'current-tenant'))->toHaveExactText('Robin Example');
        $this->expect($this->testId($page, 'signed-in-as'))->toHaveExactText('Signed in as Robin Example');
        self::assertSame([], Accessibility::violations($page));
    }

    public function testAUserWhoseEmailIsNotVerifiedLandsOnTheOnboardingWhichSaysWhy(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());
        $this->signIn($page, $this->newUser('Pat Example', verified: false));

        $page->waitForURL(Environment::app('/welcome'));
        $this->expect($page->locator('h1'))->toHaveExactText('Welcome');
        self::assertSame([], Accessibility::violations($page));
        $this->testId($page, 'sign-up-form')->locator('button[type="submit"]')->click();
        $this->expect($this->testId($page, 'form-errors'))->toContainText('Your email address is not verified.');
        self::assertSame([], Accessibility::violations($page));
    }

    public function testTheFormsOfANewOrganizationAndTenantHaveNoViolations(): void
    {
        [$page] = $this->signUp($this->newUser('Dana Example'));

        $page->goto(Environment::app('/organizations/new'));
        $this->testId($page, 'organization-form')->locator('button[type="submit"]')->click();
        $this->expect($page->locator('#organization_name_error'))->toBeVisible();
        $this->expect($page->locator('#organization_name'))->toHaveAttribute('aria-invalid', 'true');
        self::assertSame([], Accessibility::violations($page));
        $page->locator('#organization_name')->fill('Riverside Allotments');
        $this->testId($page, 'organization-form')->locator('button[type="submit"]')->click();
        $page->waitForURL(Environment::app('/organizations/*/tenants/new'));
        self::assertSame([], Accessibility::violations($page));
    }
}
