<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Accessibility;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The app shell, the error pages and the demos of web, in the light and the dark theme where a page has both.
 */
final class PagesTest extends BrowserTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function themes(): iterable
    {
        yield 'light' => [''];
        yield 'dark' => ['?theme=dark'];
    }

    #[DataProvider('themes')]
    public function testTheAppShellWithItsToastsAndItsDrawerHasNoViolations(string $theme): void
    {
        $page = $this->newPage();
        $page->setViewportSize(1280, 800);
        $page->goto(Environment::app('/_components/shell' . $theme));
        $found = ['shell' => Accessibility::violations($page)];

        $this->testId($page, 'flash')->getByRole('button')->click();
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toHaveCount(4);
        $found['flash toasts'] = Accessibility::violations($page);

        $page->setViewportSize(375, 800);
        $page->goto(Environment::app('/_components/shell' . $theme));
        $this->testId($page, 'sidebar-trigger')->click();
        $this->expect($page->locator('dialog[open]:has([data-test="navigation"])'))->toBeVisible();
        $found['drawer'] = Accessibility::violations($page);

        self::assertSame([], array_filter($found));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function demos(): iterable
    {
        yield 'errors' => ['/_components/errors'];
        yield 'errors, dark' => ['/_components/errors?theme=dark'];
        yield 'form' => ['/_components/form'];
        yield 'turbo' => ['/_components/turbo'];
        yield 'invitation without a token' => ['/invitation'];
        yield 'error page without login' => ['/_components/errors/api/server-error'];
    }

    #[DataProvider('demos')]
    public function testADemoHasNoViolations(string $path): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app($path));

        self::assertSame([], Accessibility::violations($page));
    }

    public function testARefusedFormHasNoViolations(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app('/_components/form'));

        $this->testId($page, 'plant-form')->locator('button[type="submit"]')->click();
        $this->expect($page->locator('#plant_name_error'))->toBeVisible();

        self::assertSame([], Accessibility::violations($page));
    }

    public function testTheUserMenuAndTheSignedOutPageHaveNoViolations(): void
    {
        $user = $this->newUser('Robin Example');
        $page = $this->newPage();
        $page->goto(Environment::app());
        $this->signIn($page, $user);
        $this->testId($page, 'user-menu-trigger')->click();
        $this->expect($page->getByRole('menuitem', ['name' => 'Sign out']))->toBeVisible();
        $found = ['user menu' => Accessibility::violations($page)];
        $page->keyboard()->press('Escape');

        $this->signOut($page);
        $found['signed out'] = Accessibility::violations($page);

        self::assertSame([], array_filter($found));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function signedInPages(): iterable
    {
        yield 'landing page' => ['/'];
        yield 'access denied' => ['/_components/errors/denied'];
        yield 'unknown page' => ['/no-such-page'];
        yield 'error of the API' => ['/_components/errors/api/server-error'];
    }

    #[DataProvider('signedInPages')]
    public function testAPageInsideTheShellOfASignedInUserHasNoViolations(string $path): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app($path));
        $this->expect($this->testId($page, 'shell-header'))->toBeVisible();

        self::assertSame([], Accessibility::violations($page));
    }

    public function testTheGroupsOfATenantTheirFormsAndTheirDialogHaveNoViolations(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app());
        $this->testId($page, 'tenant-link')->first()->click();
        $page->waitForURL(Environment::app('/t/*'));
        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Access'])->click();
        $page->waitForURL(Environment::app('/t/*/members'));
        $this->testId($page, 'access-tabs')->getByRole('link', ['name' => 'Groups'])->click();
        $page->waitForURL(Environment::app('/t/*/groups'));
        $found = ['groups' => Accessibility::violations($page)];

        $this->testId($page, 'create-group')->click();
        $page->waitForURL(Environment::app('/t/*/groups/new'));
        $this->testId($page, 'group-submit')->click();
        $this->expect($page->locator('#group_name_error'))->toBeVisible();
        $found['refused form'] = Accessibility::violations($page);

        $page->locator('#group_name')->fill('Pruners ' . bin2hex(random_bytes(6)));
        $this->testId($page, 'group-submit')->click();
        $this->expect($this->testId($page, 'member-count'))->toHaveExactText('No members');
        $found['group'] = Accessibility::violations($page);
        $group = $page->url();

        $this->testId($page, 'add-members')->click();
        $page->waitForURL($group . '/members/add');
        $this->testId($page, 'add-member')->first()->locator('button')->click();
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toHaveCount(1);
        $found['candidates'] = Accessibility::violations($page);

        $page->goto($group . '/edit');
        $this->expect($this->testId($page, 'group-form'))->toBeVisible();
        $found['edit'] = Accessibility::violations($page);
        $page->goto($group . '/roles/assign');
        $this->testId($page, 'assign-role')->first()->locator('button')->click();
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toHaveCount(1);
        $found['roles of a group'] = Accessibility::violations($page);

        $this->testId($page, 'done')->click();
        $this->expect($this->testId($page, 'remove-member'))->toHaveCount(1);
        $this->expect($this->testId($page, 'held-role'))->toHaveCount(1);
        $found['group with a role and a member'] = Accessibility::violations($page);
        $this->testId($page, 'delete-group')->click();
        $this->expect($this->testId($page, 'delete-dialog'))->toBeVisible();
        $found['dialog'] = Accessibility::violations($page);
        $this->testId($page, 'delete-confirm')->click();
        $page->waitForURL(Environment::app('/t/*/groups'));

        self::assertSame([], array_filter($found));
    }

    public function testThePageThatDeletesATenantHasNoViolations(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app());
        $this->testId($page, 'tenant-link')->first()->click();
        $page->waitForURL(Environment::app('/t/*'));
        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Settings'])->click();
        $page->waitForURL(Environment::app('/t/*/settings'));
        $this->testId($page, 'open-deletion')->click();
        $page->waitForURL(Environment::app('/t/*/delete'));

        self::assertSame([], Accessibility::violations($page));
    }

    public function testTheInvitationsOfATenantTheirFormAndTheirDialogHaveNoViolations(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app());
        $this->testId($page, 'tenant-link')->first()->click();
        $page->waitForURL(Environment::app('/t/*'));
        $page->goto($page->url() . '/invitations?state=pending');
        $this->expect($page->locator('#state_error'))->toBeVisible();
        $found = ['refused filter' => Accessibility::violations($page)];

        $this->testId($page, 'invite')->click();
        $page->waitForURL(Environment::app('/t/*/invitations/new'));
        $this->testId($page, 'invitation-submit')->click();
        $this->expect($page->locator('#invitation_email_error'))->toBeVisible();
        $found['refused form'] = Accessibility::violations($page);

        $page->locator('#invitation_email')->fill(sprintf('invited-%s@example.com', bin2hex(random_bytes(8))));
        $this->testId($page, 'invitation-submit')->click();
        $page->waitForURL(Environment::app('/t/*/invitations'));
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toHaveCount(1);
        $found['invitations'] = Accessibility::violations($page);
        $this->testId($page, 'revoke-invitation')->first()->click();
        $this->expect($this->testId($page, 'revoke-dialog')->first())->toBeVisible();
        $found['dialog'] = Accessibility::violations($page);
        $this->testId($page, 'revoke-confirm')->first()->click();
        $this->expect($this->testId($page, 'toaster'))->toContainText('The invitation was revoked.');
        $page->goto(explode('?', $page->url())[0] . '?state=closed');
        $this->expect($this->testId($page, 'invitation-status')->first())->toHaveExactText('Revoked');
        $found['closed invitations'] = Accessibility::violations($page);

        self::assertSame([], array_filter($found));
    }

    public function testTheMembersAndTheRolesOfATenantTheirFormsAndTheirDialogHaveNoViolations(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app());
        $this->testId($page, 'tenant-link')->first()->click();
        $page->waitForURL(Environment::app('/t/*'));
        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Access'])->click();
        $page->waitForURL(Environment::app('/t/*/members'));
        $found = ['members' => Accessibility::violations($page)];
        $members = $page->url();
        $page->locator('#search')->fill('nobody');
        $this->testId($page, 'search-submit')->click();
        $this->expect($this->testId($page, 'members'))->toContainText('No member found');
        $found['a search without a match'] = Accessibility::violations($page);

        $this->testId($page, 'access-tabs')->getByRole('link', ['name' => 'Roles'])->click();
        $page->waitForURL(Environment::app('/t/*/roles'));
        $found['roles'] = Accessibility::violations($page);
        $roles = $page->url();
        $this->testId($page, 'create-role')->click();
        $page->waitForURL($roles . '/new');
        $this->testId($page, 'role-submit')->click();
        $this->expect($page->locator('#role_name_error'))->toBeVisible();
        $found['refused form'] = Accessibility::violations($page);

        $page->locator('#role_name')->fill('Greeters ' . bin2hex(random_bytes(6)));
        $page->locator('#role_can_manage_members')->check();
        $this->testId($page, 'role-submit')->click();
        $this->expect($this->testId($page, 'assignee-count'))->toHaveExactText('0 members, 0 groups');
        $role = $page->url();
        $this->testId($page, 'assign-members')->click();
        $page->waitForURL($role . '/members/assign');
        $this->testId($page, 'assign-role')->first()->locator('button')->click();
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]'))->toHaveCount(1);
        $found['candidates'] = Accessibility::violations($page);
        $page->goto($members);
        $this->testId($page, 'member-link')->first()->click();
        $this->expect($this->testId($page, 'held-role')->first())->toBeVisible();
        $found['member'] = Accessibility::violations($page);
        $this->testId($page, 'demote-owner')->click();
        $this->expect($this->testId($page, 'demote-owner-dialog'))->toBeVisible();
        $found['dialog of the ownership'] = Accessibility::violations($page);
        $page->keyboard()->press('Escape');
        $this->expect($this->testId($page, 'demote-owner-dialog'))->toBeHidden();
        $this->testId($page, 'assign-roles')->click();
        $this->expect($this->testId($page, 'assign-role')->first())->toBeVisible();
        $found['roles of a member'] = Accessibility::violations($page);

        $page->goto($role . '/groups/assign');
        $this->expect($this->testId($page, 'candidates'))->toBeVisible();
        $found['groups'] = Accessibility::violations($page);
        $page->goto($role . '/edit');
        $this->expect($this->testId($page, 'role-form'))->toBeVisible();
        $found['edit'] = Accessibility::violations($page);

        $page->goto($role);
        $found['role'] = Accessibility::violations($page);
        $this->testId($page, 'delete-role')->click();
        $this->expect($this->testId($page, 'delete-dialog'))->toBeVisible();
        $found['dialog'] = Accessibility::violations($page);
        $this->testId($page, 'delete-confirm')->click();
        $page->waitForURL($roles);

        self::assertSame([], array_filter($found));
    }

    public function testTheAuditLogOfATenantAndARefusedFilterHaveNoViolations(): void
    {
        $page = $this->newPage(TestUser::Alice);
        $page->goto(Environment::app());
        $this->testId($page, 'tenant-link')->first()->click();
        $page->waitForURL(Environment::app('/t/*'));
        $this->testId($page, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $page->waitForURL(Environment::app('/t/*/audit-log'));
        $found = ['audit log' => Accessibility::violations($page)];

        $page->locator('#actor')->fill('nobody');
        $this->testId($page, 'audit-log-filter')->click();
        $this->expect($page->locator('#actor_error'))->toBeVisible();
        $found['refused filter'] = Accessibility::violations($page);

        self::assertSame([], array_filter($found));
    }
}
