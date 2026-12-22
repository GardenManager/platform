<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Invitations;
use GardenManager\E2e\ProviderTokens;

/**
 * The link of an invitation from the email to the tenant: the owner of a tenant invites an address, and someone whose
 * account has another address opens the link.
 */
final class InvitationTest extends TenancyTestCase
{
    public function testAnInvitedPersonOpensTheLinkSignedOutSignsInAndLandsInTheTenantAsAMember(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $link = $this->invite($owner, $tenant);
        $guest = $this->newUser('Sasha Example');
        $page = $this->newPage();

        $page->goto($link);

        $this->expect($this->testId($page, 'invitation-sign-in')->locator('h1'))->toHaveExactText('You have an invitation');
        self::assertSame(Environment::app('/invitation'), $page->url());
        self::assertSame([], Accessibility::violations($page));
        $this->testId($page, 'sign-in')->click();
        $this->signIn($page, $guest);

        $page->waitForURL(Environment::app('/invitation'));
        $this->expect($this->testId($page, 'invitation-title'))->toHaveExactText('Join Robin Example');
        $this->expect($this->testId($page, 'invitation-message'))->toHaveExactText('Robin Example invited you to become a member.');
        $this->expect($this->testId($page, 'invitation-account'))->toContainText('Sasha Example');
        self::assertSame([], Accessibility::violations($page));
        $this->accept($page);

        $page->waitForURL(Environment::app('/t/' . $tenant));
        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText('Robin Example');
        $this->expect($this->testId($page, 'toaster'))->toContainText('You are a member now.');
        $this->expect($this->testId($page, 'navigation')->getByRole('link', ['name' => 'Settings']))->toHaveCount(0);

        [$other] = $this->signUp($this->newUser('Dana Example'));
        $other->goto($link);
        $this->expect($this->testId($other, 'invitation-title'))->toHaveExactText('This invitation was already used');
        self::assertSame([], Accessibility::violations($other));
    }

    public function testALinkThatExpiredOrWasRevokedSaysSoAndAMemberIsLedIntoTheTenant(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $token = ProviderTokens::accessToken($owner);
        $links = [];
        foreach (['expired', 'revoked', 'open'] as $case) {
            $email = self::address();
            $invitation = Invitations::send($token, $tenant, $email);
            $links[$case] = Invitations::linkTo($email);
            match ($case) {
                'expired' => Invitations::expire($tenant, $invitation),
                'revoked' => Invitations::revoke($token, $tenant, $invitation),
                'open' => null,
            };
        }

        foreach (['expired' => 'This invitation expired', 'revoked' => 'This invitation was withdrawn', 'open' => 'You already belong to Robin Example'] as $case => $title) {
            $owner->goto($links[$case]);
            $this->expect($this->testId($owner, 'invitation-title'))->toHaveExactText($title);
            self::assertSame([], Accessibility::violations($owner));
        }
        $this->testId($owner, 'invitation-tenant')->click();
        $owner->waitForURL(Environment::app('/t/' . $tenant));
    }
}
