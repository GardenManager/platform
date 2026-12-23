<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;

/**
 * A member without any permission leaves a tenant in the browser, and its only owner cannot.
 */
final class LeaveTenantTest extends TenancyTestCase
{
    public function testAMemberWithoutAnyPermissionLeavesTheTenantAndLandsOnTheirTenantsWithoutIt(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $user = $this->newUser('Sasha Example');
        [$member, $own] = $this->signUp($user);
        $member->goto($this->invite($owner, $tenant));
        $this->accept($member);
        $home = Environment::app('/t/' . $tenant);
        $member->waitForURL($home);
        $navigation = $this->testId($member, 'navigation');
        $this->expect($navigation->getByRole('link', ['name' => 'Access']))->toHaveCount(0);

        $navigation->getByRole('link', ['name' => 'Settings'])->click();
        $member->waitForURL($home . '/settings');
        $this->expect($this->testId($member, 'rename-form'))->toHaveCount(0);
        self::assertSame([], Accessibility::violations($member));
        $this->testId($member, 'leave-tenant')->click();
        $this->expect($this->testId($member, 'leave-dialog'))->toContainText('You lose access to the tenant at once');
        self::assertSame([], Accessibility::violations($member));
        $this->testId($member, 'leave-confirm')->click();

        $member->waitForURL(Environment::app('/'));
        $this->toast($member, 'You left Robin Example.');
        $this->expect($this->testId($member, 'tenant-link'))->toHaveExactText('Sasha Example');
        self::assertStringEndsWith('/t/' . $own, (string) $this->testId($member, 'tenant-link')->getAttribute('href'));
        $member->goto($home);
        $member->waitForURL(Environment::app('/'));
        $this->toast($member, 'That tenant is not available to you.');
        $again = $this->newPage();
        $again->goto(Environment::app());
        $this->signIn($again, $user);
        $again->waitForURL(Environment::app('/'));
        $this->expect($this->testId($again, 'tenant-link'))->toHaveExactText('Sasha Example');

        $owner->goto($home . '/audit-log?resourceType=identity.tenant&action=revoke');
        $this->entries($owner, 1);
        $actor = $this->testId($owner, 'entry-actor');
        $this->expect($actor)->toHaveCount(1);
        $this->expect($actor)->not()->toContainText('You');
        $this->testId($owner, 'entry-changes')->locator('summary')->click();
        $this->expect($this->testId($owner, 'entry-changes-table'))->toContainText((string) $actor->getAttribute('data-actor'));
    }

    public function testTheOnlyOwnerReadsWhyTheyCannotLeaveAndIsLedToTheMembers(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $home = Environment::app('/t/' . $tenant);

        $owner->goto($home . '/settings');

        $this->expect($this->testId($owner, 'membership-text'))->toContainText('You are the only owner of Robin Example');
        $this->expect($this->testId($owner, 'leave-tenant'))->toHaveCount(0);
        self::assertSame([], Accessibility::violations($owner));
        $this->testId($owner, 'open-members')->click();
        $owner->waitForURL($home . '/members');
    }
}
