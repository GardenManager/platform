<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Page\PageInterface;

/**
 * An owner of a tenant shares and hands over the ownership in the browser, while the other user is inside the tenant.
 */
final class OwnershipTest extends TenancyTestCase
{
    public function testAnOwnerMakesAMemberAnOwnerWhoThenTakesTheOwnershipAndTheFirstOwnerLeavesNothingBehind(): void
    {
        [$owner, $member, $home] = $this->ownerAndMember();
        $this->expect($this->settings($member))->toHaveCount(0);

        $this->open($owner, $home, 'Sasha Example');
        $this->testId($owner, 'promote-member')->click();
        $this->expect($this->testId($owner, 'promote-member-dialog'))->toBeVisible();
        $owner->locator('#promote_member_name')->fill('sasha');
        $this->testId($owner, 'promote-member-confirm')->click();
        $this->expect($owner->locator('#promote_member_name_error'))->toHaveExactText('This is not the name of the member. Type it as it is shown.');
        $this->expect($this->testId($owner, 'promote-member-dialog'))->toBeVisible();
        self::assertSame([], Accessibility::violations($owner));
        $owner->locator('#promote_member_name')->fill('Sasha Example');
        $this->testId($owner, 'promote-member-confirm')->click();
        $this->toast($owner, 'The member is an owner now.');
        $this->expect($this->testId($owner, 'membership'))->toHaveExactText('Owner');

        $member->goto($home);
        $this->settings($member)->click();
        $member->waitForURL($home . '/settings');
        $this->open($member, $home, 'Robin Example');
        $this->testId($member, 'demote-owner')->click();
        $this->testId($member, 'demote-owner-confirm')->click();
        $this->toast($member, 'The owner is a member now.');

        $owner->goto($home);
        $this->expect($this->testId($owner, 'tenant-name'))->toBeVisible();
        $this->expect($this->settings($owner))->toHaveCount(0);

        $member->goto($home . '/audit-log?resourceType=identity.membership&action=update');
        $this->entries($member, 2);
        $member->goto($home . '/audit-log?action=revoke');
        $this->entries($member, 1);
    }

    public function testTheOnlyOwnerHandsTheTenantOverAndLeavesIt(): void
    {
        [$owner, $member, $home] = $this->ownerAndMember();
        $this->open($owner, $home, 'Robin Example');
        $this->testId($owner, 'demote-owner')->click();
        $this->testId($owner, 'demote-owner-confirm')->click();
        $this->toast($owner, 'This is the last owner of the tenant. Make someone else an owner first.');

        $this->open($owner, $home, 'Sasha Example');
        $this->testId($owner, 'transfer-ownership')->click();
        $this->expect($this->testId($owner, 'transfer-ownership-dialog'))->toBeVisible();
        self::assertSame([], Accessibility::violations($owner));
        $this->expect($owner->locator('#transfer_ownership_fromUserId option:checked'))->toHaveExactText('Robin Example');
        $owner->locator('#transfer_ownership_name')->fill('Sasha Example');
        $this->testId($owner, 'transfer-ownership-confirm')->click();
        $owner->waitForURL($home);
        $this->toast($owner, 'The ownership was transferred.');
        $this->expect($this->settings($owner))->toHaveCount(0);

        $this->open($member, $home, 'Robin Example');
        $this->expect($this->testId($member, 'membership'))->toHaveExactText('Member');
        $this->testId($member, 'remove-member')->click();
        $this->testId($member, 'remove-confirm')->click();
        $this->toast($member, 'The member no longer belongs to the tenant.');
        $this->expect($this->testId($member, 'member-link'))->toHaveExactText('Sasha Example');
    }

    /**
     * @return array{PageInterface, PageInterface, string} the pages of the owner and of a member, inside the tenant of the owner, and its URL
     */
    private function ownerAndMember(): array
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        [$member] = $this->signUp($this->newUser('Sasha Example'));
        $member->goto($this->invite($owner, $tenant));
        $this->accept($member);
        $home = Environment::app('/t/' . $tenant);
        $member->waitForURL($home);

        return [$owner, $member, $home];
    }

    private function open(PageInterface $page, string $home, string $member): void
    {
        $page->goto($home . '/members');
        $this->testId($page, 'member-link')->getByText($member)->click();
        $page->waitForURL($home . '/members/*');
    }

    private function settings(PageInterface $page): \Playwright\Locator\LocatorInterface
    {
        return $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Settings']);
    }
}
