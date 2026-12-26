<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;

/**
 * An admin of the organization deletes a tenant in the browser, and an owner who is none cannot.
 */
final class DeleteTenantTest extends TenancyTestCase
{
    public function testTheAdminOfAPersonalOrganizationDeletesTheTenantByItsNameAndMaySignUpAgain(): void
    {
        $user = $this->newUser('Robin Example');
        [$admin, $tenant] = $this->signUp($user);
        $home = Environment::app('/t/' . $tenant);
        $this->testId($admin, 'navigation')->getByRole('link', ['name' => 'Settings'])->click();
        $admin->waitForURL($home . '/settings');
        self::assertSame([], Accessibility::violations($admin));
        $this->testId($admin, 'open-deletion')->click();
        $admin->waitForURL($home . '/delete');
        $this->expect($admin->locator('h1'))->toHaveExactText('Delete Robin Example?');

        $admin->locator('#delete_tenant_name')->fill('robin');
        $this->testId($admin, 'delete-confirm')->click();
        $this->expect($this->testId($admin, 'form-errors'))->toContainText('This is not the name of the tenant.');
        self::assertSame([], Accessibility::violations($admin));
        $admin->locator('#delete_tenant_name')->fill('Robin Example');
        $this->testId($admin, 'delete-confirm')->click();

        $this->toast($admin, 'Robin Example is being deleted.');
        Arrival::await(
            static function () use ($admin): ?true {
                $admin->goto(Environment::app('/'));

                return '/welcome' === parse_url($admin->url(), PHP_URL_PATH) ? true : null;
            },
            static fn(int $seconds): string => sprintf('The user still has the deleted tenant after %d s.', $seconds),
        );
        $this->testId($admin, 'sign-up-form')->locator('button[type="submit"]')->click();
        $admin->waitForURL(Environment::app('/t/**'));
        self::assertNotSame($tenant, $this->tenantOf($admin));
    }

    public function testAMemberSeesNoDeletion(): void
    {
        [$admin, $tenant] = $this->signUp($this->newUser('Robin Example'));
        [$member] = $this->signUp($this->newUser('Sasha Example'));
        $member->goto($this->invite($admin, $tenant));
        $this->accept($member);
        $home = Environment::app('/t/' . $tenant);
        $member->waitForURL($home);

        $member->goto($home . '/settings');
        $this->expect($this->testId($member, 'leave-tenant'))->toBeVisible();
        $this->expect($this->testId($member, 'deletion-section'))->toHaveCount(0);
        $member->goto($home . '/delete');
        $this->expect($this->testId($member, 'error-page'))->toHaveAttribute('data-status', '403');
    }
}
