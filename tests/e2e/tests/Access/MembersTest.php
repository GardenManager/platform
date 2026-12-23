<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;

/**
 * A member of a tenant removed in the browser while their own session is inside the tenant, and one who leaves it.
 */
final class MembersTest extends TenancyTestCase
{
    public function testAMemberRemovedWhileInsideTheTenantLandsOnTheirTenantsWithoutIt(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        [$member, $own] = $this->signUp($this->newUser('Sasha Example'));
        $member->goto($this->invite($owner, $tenant));
        $this->accept($member);
        $home = Environment::app('/t/' . $tenant);
        $member->waitForURL($home);

        $owner->goto($home . '/members');
        $this->expect($this->testId($owner, 'member-link'))->toHaveCount(2);
        $owner->locator('#search')->fill('SASHA');
        $this->testId($owner, 'search-submit')->click();
        $owner->waitForURL($home . '/members?search=SASHA');
        $this->expect($this->testId($owner, 'member-link'))->toHaveExactText('Sasha Example');
        $this->testId($owner, 'member-link')->click();
        $this->testId($owner, 'assign-roles')->click();
        $owner->getByRole('button', ['name' => 'Assign Auditor'])->click();
        $this->toast($owner, 'The role is assigned.');
        $member->goto($home);
        $this->expect($this->testId($member, 'navigation')->getByRole('link', ['name' => 'Audit log']))->toBeVisible();

        $this->testId($owner, 'done')->click();
        $this->testId($owner, 'remove-member')->click();
        $this->expect($this->testId($owner, 'lost-roles'))->toContainText('Auditor');
        self::assertSame([], Accessibility::violations($owner));
        $this->testId($owner, 'remove-confirm')->click();
        $owner->waitForURL($home . '/members');
        $this->toast($owner, 'The member no longer belongs to the tenant.');
        $this->expect($this->testId($owner, 'member-link'))->toHaveExactText('Robin Example');

        $this->testId($member, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $member->waitForURL(Environment::app('/'));
        $this->toast($member, 'That tenant is not available to you.');
        $this->expect($this->testId($member, 'error-page'))->toHaveCount(0);
        $this->expect($this->testId($member, 'tenant-link'))->toHaveCount(1);
        self::assertStringEndsWith('/t/' . $own, (string) $this->testId($member, 'tenant-link')->getAttribute('href'));

        $owner->goto($home . '/audit-log?resourceType=identity.membership&action=delete');
        $this->entries($owner, 1);
    }

    public function testAMemberWhoManagesTheMembersLeavesTheTenant(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        [$member] = $this->signUp($this->newUser('Sasha Example'));
        $member->goto($this->invite($owner, $tenant));
        $this->accept($member);
        $home = Environment::app('/t/' . $tenant);
        $member->waitForURL($home);
        $owner->goto($home . '/members');
        $this->testId($owner, 'member-link')->getByText('Sasha Example')->click();
        $this->testId($owner, 'assign-roles')->click();
        $owner->getByRole('button', ['name' => 'Assign Administrator'])->click();
        $this->toast($owner, 'The role is assigned.');

        $member->goto($home . '/members');
        $this->testId($member, 'member-link')->getByText('Robin Example')->click();
        $this->expect($this->testId($member, 'membership'))->toHaveExactText('Owner');
        $this->expect($this->testId($member, 'remove-member'))->toHaveCount(0);
        $member->goto($home . '/members');
        $this->testId($member, 'member-link')->getByText('Sasha Example')->click();
        $this->testId($member, 'leave-link')->click();
        $member->waitForURL($home . '/settings#membership');
        $this->testId($member, 'leave-tenant')->click();
        $this->testId($member, 'leave-confirm')->click();

        $member->waitForURL(Environment::app('/'));
        $this->toast($member, 'You left');
        $this->expect($this->testId($member, 'tenant-link'))->toHaveCount(1);
        $owner->goto($home . '/members');
        $this->expect($this->testId($owner, 'member-link'))->toHaveExactText('Robin Example');
    }
}
