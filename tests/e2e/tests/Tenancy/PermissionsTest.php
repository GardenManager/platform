<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Environment;

/**
 * What web shows of a tenant by the permissions of the user, which identity answers from OpenFGA; the APIs still check
 * every permission.
 */
final class PermissionsTest extends TenancyTestCase
{
    public function testAMemberWithoutThePermissionSeesNoAuditLogEntryAndAuditRefusesItsUrl(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $this->expect($this->testId($owner, 'navigation')->getByRole('link', ['name' => 'Audit log']))->toBeVisible();
        $this->expect($this->testId($owner, 'navigation')->getByRole('link', ['name' => 'Access']))->toBeVisible();
        [$page] = $this->signUp($this->newUser('Sasha Example'));

        $page->goto($this->invite($owner, $tenant));
        $this->accept($page);
        $page->waitForURL(Environment::app('/t/' . $tenant));

        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText('Robin Example');
        $navigation = $this->testId($page, 'navigation');
        $this->expect($navigation->getByRole('link', ['name' => 'Home']))->toBeVisible();
        $this->expect($navigation->getByRole('link', ['name' => 'Audit log']))->toHaveCount(0);
        $this->expect($navigation->getByRole('link', ['name' => 'Access']))->toHaveCount(0);
        $this->expect($navigation->getByRole('link', ['name' => 'Settings']))->toBeVisible();

        $page->goto(Environment::app('/t/' . $tenant . '/audit-log'));

        $this->expect($this->testId($page, 'error-page'))->toHaveAttribute('data-status', '403');
        $this->expect($this->testId($page, 'error-title'))->toHaveExactText('Access denied');
        $this->expect($this->testId($page, 'audit-log-entries'))->toHaveCount(0);
    }
}
