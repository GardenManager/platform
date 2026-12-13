<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Environment;

/**
 * After the session of web ends, a new login enters the tenant the user opened last. GM-59 replaces the end of the
 * session with a logout.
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

        $again = $this->newPage();
        $again->goto(Environment::app());
        $this->signIn($again, $user);

        $again->waitForURL(Environment::app('/t/' . $allotments));
        $this->expect($this->testId($again, 'tenant-name'))->toHaveExactText('Allotment East');
    }
}
