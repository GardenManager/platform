<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\StoredTenants;

/**
 * A tenant that is being set up, in the list, in the switcher and on the page that waits for it.
 */
final class PendingTenantTest extends TenancyTestCase
{
    public function testATenantIsMarkedAndNotEnteredWhileItIsSetUpAndThePageLearnsOfItsFailureByItself(): void
    {
        $user = $this->newUser('Quinn Example');
        [$page] = $this->signUp($user);
        $id = StoredTenants::pending($user, 'Hill plots');

        $page->goto(Environment::app('/'));
        $row = $page->locator('[data-test="my-tenants"] tbody tr:has-text("Hill plots")');
        $this->expect($row)->toContainText('Being set up');
        $this->expect($row->getByRole('link'))->toHaveCount(0);
        $this->testId($page, 'tenant-switcher-trigger')->click();
        $marked = $this->testId($page, 'tenant-switcher-unavailable');
        $this->expect($marked)->toContainText('Being set up');
        $this->expect($marked)->toHaveAttribute('aria-disabled', 'true');
        self::assertSame([], Accessibility::violations($page));

        $page->goto(Environment::app('/tenants/' . self::ulid($id) . '/pending'));
        $this->expect($page->locator('main h1'))->toContainText('Setting up Hill plots');
        self::assertSame([], Accessibility::violations($page));
        PageMark::set($page);

        StoredTenants::fail($id);

        $this->expect($page->locator('main h1'))->toContainText('Hill plots could not be set up');
        self::assertTrue(PageMark::isSet($page), 'The page was not loaded again.');
        self::assertSame([], Accessibility::violations($page));
        $this->testId($page, 'pending-home')->click();
        $page->waitForURL(Environment::app('/'));
        $this->expect($row)->toContainText('Setup failed');
    }

    private static function ulid(string $uuid): string
    {
        $bits = '00' . implode('', array_map(static fn(string $nibble): string => str_pad(decbin((int) hexdec($nibble)), 4, '0', STR_PAD_LEFT), str_split(str_replace('-', '', $uuid))));

        return implode('', array_map(static fn(string $five): string => '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[(int) bindec($five)], str_split($bits, 5)));
    }
}
