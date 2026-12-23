<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Invitations;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Page\PageInterface;

/**
 * The invitations of a tenant that its owner sends, sends again and revokes in the browser, up to the guest who opens
 * the link of the email.
 */
final class InvitationsTest extends TenancyTestCase
{
    private const int LATE_SECONDS = 5;

    /** Submits the form of the page twice at the same time, as an impatient user does past the disabled button. */
    private const string SUBMIT_TWICE = <<<'JS'
        async () => {
            const form = document.querySelector('[data-test="invitation-form"]');
            const send = () => fetch(form.action, {method: 'POST', body: new URLSearchParams(new FormData(form))});
            return (await Promise.all([send(), send()])).map((answer) => `${answer.status} ${new URL(answer.url).pathname}`).join(', ');
        }
        JS;

    public function testAnInvitedAddressGetsTheEmailAndItsLinkMakesTheGuestAMember(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $home = Environment::app('/t/' . $tenant);
        $email = self::address();

        $owner->goto($home . '/members');
        $this->testId($owner, 'invite')->click();
        $owner->waitForURL($home . '/invitations/new');
        self::assertSame([], Accessibility::violations($owner));
        $owner->locator('#invitation_email')->fill($email);
        $this->testId($owner, 'invitation-submit')->click();

        $owner->waitForURL($home . '/invitations');
        $this->toast($owner, 'The invitation is on its way.');
        $this->expect($this->testId($owner, 'invitation-email'))->toHaveExactText($email);
        $this->expect($this->testId($owner, 'invitation-status'))->toHaveExactText('Pending');
        $this->expect($this->testId($owner, 'invitation-inviter'))->toHaveExactText('Robin Example');
        self::assertSame([], Accessibility::violations($owner));

        [$guest] = $this->signUp($this->newUser('Sasha Example'));
        $guest->goto(Invitations::linkTo($email));
        $this->accept($guest);
        $guest->waitForURL($home);
        $this->expect($this->testId($guest, 'tenant-name'))->toHaveExactText('Robin Example');

        $owner->goto($home . '/invitations');
        $this->expect($this->testId($owner, 'empty-state'))->toContainText('No open invitations');
        $this->showClosed($owner);
        $this->expect($this->testId($owner, 'invitation-status'))->toHaveExactText('Accepted');
        $this->expect($this->testId($owner, 'invitation-email'))->toHaveExactText('Address erased');
        $owner->goto($home . '/members');
        $this->expect($this->testId($owner, 'member-link'))->toHaveCount(2);

        $guest->goto($home . '/invitations');
        $this->expect($this->testId($guest, 'error-page'))->toHaveAttribute('data-status', '403');
        $guest->goto($home . '/invitations/new');
        $this->expect($this->testId($guest, 'error-page'))->toHaveAttribute('data-status', '403');
    }

    public function testAFormSentTwiceAtOnceCreatesOneInvitationAndSendsOneEmail(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $list = '/t/' . $tenant . '/invitations';
        $email = self::address();
        $owner->goto(Environment::app($list . '/new'));
        $owner->locator('#invitation_email')->fill($email);

        self::assertSame(sprintf('200 %1$s, 200 %1$s', $list), $owner->evaluate(self::SUBMIT_TWICE));

        $owner->goto(Environment::app($list));
        $this->expect($this->testId($owner, 'invitation-email'))->toHaveExactText($email);
        // The email of the button was asked for last. The partitions of the topic have no order between them, so one of the
        // form that is late gets a few seconds more; InvitationApiTest of identity counts the commands themselves.
        $this->testId($owner, 'resend-invitation')->locator('button')->click();
        $this->toast($owner, 'The invitation is on its way again.');
        Invitations::linkInForce($tenant, $email);
        sleep(self::LATE_SECONDS);
        self::assertCount(2, Invitations::emailsTo($email), 'The form sent one email, the button the other.');
    }

    public function testAnInvitationSentAgainWorksWithItsNewLinkOnlyAndARevokedOneAdmitsNobody(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $list = Environment::app('/t/' . $tenant . '/invitations');
        $email = self::address();
        $first = $this->inviteInTheBrowser($owner, $list, $email);

        // The address has an open invitation already.
        $owner->goto($list . '/new');
        $owner->locator('#invitation_email')->fill(strtoupper($email));
        $this->testId($owner, 'invitation-submit')->click();
        $this->expect($this->testId($owner, 'form-errors'))->toContainText('There is an open invitation for this address already.');
        self::assertSame([], Accessibility::violations($owner));
        $this->testId($owner, 'resend-open')->click();
        $owner->waitForURL($list);
        $this->toast($owner, 'The invitation is on its way again. Its earlier link no longer works.');
        $second = Invitations::linkTo($email, 2);
        self::assertNotSame($first, $second);

        [$guest] = $this->signUp($this->newUser('Sasha Example'));
        $guest->goto($first);
        $this->expect($this->testId($guest, 'invitation-form'))->toHaveCount(0);
        $guest->goto($second);
        $this->expect($this->testId($guest, 'invitation-title'))->toHaveExactText('Join Robin Example');

        $this->testId($owner, 'revoke-invitation')->click();
        $this->expect($this->testId($owner, 'revoke-dialog'))->toContainText($email);
        self::assertSame([], Accessibility::violations($owner));
        $this->testId($owner, 'revoke-confirm')->click();
        $this->toast($owner, 'The invitation was revoked. Its link no longer works.');
        $this->expect($this->testId($owner, 'empty-state'))->toContainText('No open invitations');
        $this->showClosed($owner);
        $this->expect($this->testId($owner, 'invitation-status'))->toHaveExactText('Revoked');
        self::assertSame([], Accessibility::violations($owner));

        $this->accept($guest);
        $this->expect($this->testId($guest, 'invitation-title'))->toHaveExactText('This invitation was withdrawn');
    }

    /**
     * Returns the link of the email.
     */
    private function inviteInTheBrowser(PageInterface $page, string $list, string $email): string
    {
        $page->goto($list . '/new');
        $page->locator('#invitation_email')->fill($email);
        $this->testId($page, 'invitation-submit')->click();
        $page->waitForURL($list);

        return Invitations::linkTo($email);
    }

    private function showClosed(PageInterface $page): void
    {
        $page->locator('#state')->selectOption('closed');
        $this->testId($page, 'filter-submit')->click();
        $page->waitForURL(Environment::app('/t/*/invitations?state=closed'));
    }
}
