<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Environment;

/**
 * After a logout, the next login enters the tenant the user opened last.
 */
final class LastUsedTenantTest extends TenancyTestCase
{
    public function testANewLoginEntersTheLastUsedTenant(): void
    {
        $user = $this->newUser('Jo Example');
        [$page, $personal] = $this->signUp($user);
        $allotments = $this->createTenant($page, 'Riverside Allotments', 'Allotment East');
        $page->goto(Environment::app('/t/' . $personal));
        $page->goto(Environment::app('/t/' . $allotments . '/settings'));

        $this->signOut($page);
        $this->testId($page, 'sign-in-again')->click();
        $this->signIn($page, $user);

        $page->waitForURL(Environment::app('/t/' . $allotments));
        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText('Allotment East');
    }
}
