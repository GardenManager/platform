<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Page\PageInterface;

/**
 * The roles of a tenant in the browser: what a role gives to the members of a group and to a member, where a member sees
 * it come from, and what is left once it is taken back.
 */
final class RolesTest extends TenancyTestCase
{
    public function testARoleReachesAMemberThroughAGroupAndDirectlyAndTheMemberSeesWhatItAllows(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        [$member] = $this->signUp($this->newUser('Sasha Example'));
        $member->goto($this->invite($owner, $tenant));
        $this->accept($member);
        $home = Environment::app('/t/' . $tenant);
        $member->waitForURL($home);
        $this->expect($this->testId($member, 'navigation')->getByRole('link', ['name' => 'Audit log']))->toHaveCount(0);

        $owner->goto($home . '/groups/new');
        $owner->locator('#group_name')->fill('Pruners');
        $this->testId($owner, 'group-submit')->click();
        $this->testId($owner, 'add-members')->click();
        $owner->getByRole('button', ['name' => 'Add Sasha Example'])->click();
        $this->toast($owner, 'The member is in the group now.');

        $owner->goto($home . '/roles');
        $this->expect($this->testId($owner, 'role-link'))->toHaveCount(2);
        $this->testId($owner, 'create-role')->click();
        $owner->locator('#role_name')->fill('Log readers');
        $owner->locator('#role_can_view_audit_log')->check();
        $this->testId($owner, 'role-submit')->click();
        $this->expect($this->testId($owner, 'role-permission'))->toHaveExactText('See the audit log');
        $role = $owner->url();
        $this->testId($owner, 'assign-groups')->click();
        $owner->getByRole('button', ['name' => 'Assign Pruners'])->click();
        $this->toast($owner, 'The role is assigned.');

        $this->navigation($member, $home, 'Audit log', true);
        $this->testId($member, 'navigation')->getByRole('link', ['name' => 'Audit log'])->click();
        $member->waitForURL($home . '/audit-log');
        $this->expect($this->testId($member, 'error-page'))->toHaveCount(0);

        $owner->goto($home . '/members');
        $this->testId($owner, 'member-link')->getByText('Sasha Example')->click();
        $this->expect($this->testId($owner, 'held-role'))->toHaveText('Log readers through the group Pruners');
        $this->expect($owner->locator('[data-permission="can_view_audit_log"] [data-test="permission-source"]'))->toHaveText('Role Log readers, through the group Pruners');
        $this->testId($owner, 'assign-roles')->click();
        $owner->getByRole('button', ['name' => 'Assign Administrator'])->click();
        $this->toast($owner, 'The role is assigned.');

        $this->navigation($member, $home, 'Access', true);
        $this->testId($member, 'navigation')->getByRole('link', ['name' => 'Access'])->click();
        $this->testId($member, 'member-link')->getByText('Sasha Example')->click();
        $member->getByRole('button', ['name' => 'Remove Administrator'])->click();
        $member->waitForURL($home);
        $this->toast($member, 'The role is no longer assigned.');
        $this->expect($this->testId($member, 'navigation')->getByRole('link', ['name' => 'Access']))->toHaveCount(0);
        $this->expect($this->testId($member, 'navigation')->getByRole('link', ['name' => 'Audit log']))->toBeVisible();

        $owner->goto($role);
        $this->testId($owner, 'delete-role')->click();
        $this->expect($this->testId($owner, 'delete-dialog'))->toContainText('Group Pruners');
        $this->testId($owner, 'delete-confirm')->click();
        $owner->waitForURL($home . '/roles');
        $this->toast($owner, 'The role was deleted.');
        $this->navigation($member, $home, 'Audit log', false);

        $log = $home . '/audit-log?resourceType=identity.role&action=';
        foreach (['grant' => 2, 'revoke' => 2] as $action => $count) {
            $owner->goto($log . $action);
            $this->entries($owner, $count);
        }
    }

    /**
     * Opens the page until its navigation shows the entry or no longer does, as OpenFGA may answer a member of a group from
     * its cache for up to 10 seconds.
     */
    private function navigation(PageInterface $page, string $url, string $entry, bool $shown): void
    {
        Arrival::await(
            function () use ($page, $url, $entry, $shown): ?true {
                $page->goto($url);

                return $shown === ($this->testId($page, 'navigation')->getByRole('link', ['name' => $entry])->count() > 0) ? true : null;
            },
            static fn(int $seconds): string => sprintf('The navigation of %s %s the entry %s after %d s.', $url, $shown ? 'lacks' : 'still shows', $entry, $seconds),
        );
    }
}
