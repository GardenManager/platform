<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;

/**
 * An owner of a tenant shares and hands over the ownership in the browser, while the other user is inside the tenant.
 * Robin created the tenant at the sign-up, so they administer its organization and keep the tenant whatever their
 * membership is; Sasha holds what their membership gives them.
 */
final class OwnershipTest extends TenancyTestCase
{
    public function testAMemberMadeAnOwnerManagesTheTenantUntilTheyAreMadeAMemberAgain(): void
    {
        [$robin, $sasha, $home] = $this->ownerAndMember();
        $this->expect($this->settings($sasha))->toHaveCount(0);

        $this->open($robin, $home, 'Sasha Example');
        $this->testId($robin, 'promote-member')->click();
        $this->expect($this->testId($robin, 'promote-member-dialog'))->toBeVisible();
        $robin->locator('#promote_member_name')->fill('sasha');
        $this->testId($robin, 'promote-member-confirm')->click();
        $this->expect($robin->locator('#promote_member_name_error'))->toHaveExactText('This is not the name of the member. Type it as it is shown.');
        $this->expect($this->testId($robin, 'promote-member-dialog'))->toBeVisible();
        self::assertSame([], Accessibility::violations($robin));
        $robin->locator('#promote_member_name')->fill('Sasha Example');
        $this->testId($robin, 'promote-member-confirm')->click();
        $this->toast($robin, 'The member is an owner now.');
        $this->expect($this->testId($robin, 'membership'))->toHaveExactText('Owner');

        $sasha->goto($home);
        $this->settings($sasha)->click();
        $sasha->waitForURL($home . '/settings');

        $this->testId($robin, 'demote-owner')->click();
        $this->testId($robin, 'demote-owner-confirm')->click();
        $this->toast($robin, 'The owner is a member now.');
        $sasha->goto($home);
        $this->expect($this->testId($sasha, 'tenant-name'))->toBeVisible();
        $this->expect($this->settings($sasha))->toHaveCount(0);

        $robin->goto($home . '/audit-log?resourceType=identity.membership&action=update');
        $this->entries($robin, 2);
        $robin->goto($home . '/audit-log?action=revoke');
        $this->entries($robin, 1);
    }

    public function testTheOnlyOwnerHandsTheTenantOverAndTheNewOneHandsItBack(): void
    {
        [$robin, $sasha, $home] = $this->ownerAndMember();
        $this->open($robin, $home, 'Robin Example');
        $this->testId($robin, 'demote-owner')->click();
        $this->testId($robin, 'demote-owner-confirm')->click();
        $this->toast($robin, 'This is the last owner of the tenant. Make someone else an owner first.');

        $this->open($robin, $home, 'Sasha Example');
        $this->testId($robin, 'transfer-ownership')->click();
        $this->expect($this->testId($robin, 'transfer-ownership-dialog'))->toBeVisible();
        self::assertSame([], Accessibility::violations($robin));
        $this->expect($robin->locator('#transfer_ownership_fromUserId option:checked'))->toHaveExactText('Robin Example');
        $robin->locator('#transfer_ownership_name')->fill('Sasha Example');
        $this->testId($robin, 'transfer-ownership-confirm')->click();
        $this->toast($robin, 'The ownership was transferred.');
        $this->expect($this->testId($robin, 'membership'))->toHaveExactText('Owner');

        $this->open($sasha, $home, 'Robin Example');
        $this->expect($this->testId($sasha, 'membership'))->toHaveExactText('Member');
        $this->testId($sasha, 'transfer-ownership')->click();
        $sasha->locator('#transfer_ownership_name')->fill('Robin Example');
        $this->testId($sasha, 'transfer-ownership-confirm')->click();
        $sasha->waitForURL($home);
        $this->toast($sasha, 'The ownership was transferred.');
        $this->expect($this->settings($sasha))->toHaveCount(0);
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

    private function settings(PageInterface $page): LocatorInterface
    {
        return $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Settings']);
    }
}
