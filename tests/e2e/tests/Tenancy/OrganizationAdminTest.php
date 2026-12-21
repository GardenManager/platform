<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\StoredOrganizationAdmins;

/**
 * An admin of an organization reaches its tenants in web without a membership of them, until the admin is revoked.
 */
final class OrganizationAdminTest extends TenancyTestCase
{
    public function testAnAdminSeesAndOpensTheTenantsOfTheOrganizationAndLeavesThemOnceRevoked(): void
    {
        [$owner] = $this->signUp($this->newUser('Robin Example'));
        $form = $this->createOrganization($owner, 'Parks Department');
        self::assertMatchesRegularExpression('#^/organizations/([0-9A-HJKMNP-TV-Z]{26})/tenants/new$#', $form);
        $organization = substr($form, strlen('/organizations/'), 26);
        $owner->locator('#tenant_name')->fill('Riverside Park');
        $this->testId($owner, 'tenant-form')->locator('button[type="submit"]')->click();
        $owner->waitForURL(Environment::app('/t/**'));
        $park = $this->tenantOf($owner);

        $user = $this->newUser('Sasha Example');
        [$page] = $this->signUp($user);
        StoredOrganizationAdmins::grant($organization, $user);

        $page->goto(Environment::app('/'));
        $tenants = $this->testId($page, 'my-tenants');
        $this->expect($tenants->locator('[data-test="tenant-link"]'))->toHaveCount(2);
        $this->expect($tenants->locator('tbody tr:has-text("Riverside Park") [data-test="tenant-access"]'))->toHaveExactText('Organization admin');
        $this->expect($tenants->locator('tbody tr:has-text("Sasha Example") [data-test="tenant-access"]'))->toHaveExactText('Member');
        $this->testId($page, 'tenant-switcher-trigger')->click();
        $menu = $this->testId($page, 'tenant-switcher')->getByRole('menu');
        $this->expect($menu)->toBeVisible();
        $administered = $menu->getByRole('menuitem', ['name' => 'Riverside Park']);
        $this->expect($administered->locator('[data-test="tenant-switcher-administered"]'))->toHaveExactText('Organization admin');
        $this->expect($menu->getByRole('menuitem', ['name' => 'Sasha Example'])->locator('[data-test="tenant-switcher-administered"]'))->toHaveCount(0);
        self::assertSame([], Accessibility::violations($page));

        $administered->click();

        $page->waitForURL(Environment::app('/t/' . $park));
        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText('Riverside Park');
        $this->expect($this->testId($page, 'current-tenant'))->toHaveExactText('Riverside Park');
        $settings = $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Settings']);
        $this->expect($settings)->toBeVisible();

        StoredOrganizationAdmins::revoke($organization, $user);
        $settings->click();

        $page->waitForURL(Environment::app('/'));
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toContainText('That tenant is not available to you.');
        $this->expect($this->testId($page, 'error-page'))->toHaveCount(0);
        $this->expect($this->testId($page, 'tenant-link'))->toHaveExactText('Sasha Example');
    }
}
