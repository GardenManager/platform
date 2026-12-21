<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Environment;

/**
 * A user who does not administer an organization, whose request to create a tenant of it OpenFGA denies.
 */
final class ForeignOrganizationTest extends TenancyTestCase
{
    public function testATenantOfAnOrganizationTheUserDoesNotAdministerIsDeniedWithTheAccessDeniedPage(): void
    {
        [$owner] = $this->signUp($this->newUser('Kim Example'));
        $form = $this->createOrganization($owner, 'Riverside Allotments');
        [$page] = $this->signUp($this->newUser('Lee Example'));

        $page->goto(Environment::app($form));
        $page->locator('#tenant_name')->fill('Allotment West');
        $this->testId($page, 'tenant-form')->locator('button[type="submit"]')->click();

        $error = $this->testId($page, 'error-page');
        $this->expect($error)->toHaveAttribute('data-status', '403');
        $this->expect($this->testId($page, 'error-title'))->toHaveExactText('Access denied');
        $page->goto(Environment::app('/'));
        $this->expect($this->testId($page, 'tenant-link'))->toHaveExactText('Lee Example');
    }
}
