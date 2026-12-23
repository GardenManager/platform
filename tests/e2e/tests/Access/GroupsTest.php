<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Page\PageInterface;

/**
 * The groups of a tenant in the browser, from the invitation of a member to the entries of the audit log.
 */
final class GroupsTest extends TenancyTestCase
{
    public function testAnOwnerPutsAMemberIntoAGroupTakesThemOutAndDeletesTheGroupAndTheAuditLogTellsIt(): void
    {
        [$owner, $tenant] = $this->signUp($this->newUser('Robin Example'));
        [$member] = $this->signUp($this->newUser('Sasha Example'));
        $member->goto($this->invite($owner, $tenant));
        $this->accept($member);
        $member->waitForURL(Environment::app('/t/' . $tenant));

        $groups = Environment::app('/t/' . $tenant . '/groups');
        $this->testId($owner, 'navigation')->getByRole('link', ['name' => 'Groups'])->click();
        $owner->waitForURL($groups);
        $this->testId($owner, 'create-group')->click();
        $owner->waitForURL($groups . '/new');
        $owner->locator('#group_name')->fill('Pruners');
        $owner->locator('#group_description')->fill('In winter.');
        $this->testId($owner, 'group-submit')->click();
        $this->expect($this->testId($owner, 'group-description'))->toHaveExactText('In winter.');
        $group = $owner->url();

        $this->testId($owner, 'add-members')->click();
        $owner->waitForURL($group . '/members/add');
        $this->expect($this->testId($owner, 'add-member'))->toHaveCount(2);
        $owner->getByRole('button', ['name' => 'Add Sasha Example'])->click();
        $this->toast($owner, 'The member is in the group now.');
        $this->expect($this->testId($owner, 'add-member'))->toHaveCount(1);
        $this->testId($owner, 'back-to-group')->click();
        $owner->waitForURL($group);
        $this->expect($this->testId($owner, 'member-count'))->toHaveExactText('1 member');

        $member->goto($group);
        $this->expect($this->testId($member, 'error-page'))->toHaveAttribute('data-status', '403');
        $this->expect($this->testId($member, 'navigation')->getByRole('link', ['name' => 'Groups']))->toHaveCount(0);

        $owner->getByRole('button', ['name' => 'Remove Sasha Example'])->click();
        $this->toast($owner, 'The member is no longer in the group.');
        $this->expect($this->testId($owner, 'member-count'))->toHaveExactText('No members');
        $this->testId($owner, 'add-members')->click();
        $owner->getByRole('button', ['name' => 'Add Sasha Example'])->click();
        $this->expect($this->testId($owner, 'add-member'))->toHaveCount(1);
        $this->testId($owner, 'back-to-group')->click();
        $this->testId($owner, 'delete-group')->click();
        $dialog = $this->testId($owner, 'delete-dialog');
        $this->expect($dialog)->toContainText('1 member loses what the group allows them');
        $this->testId($owner, 'delete-confirm')->click();
        $owner->waitForURL($groups);
        $this->toast($owner, 'The group was deleted.');
        $this->expect($this->testId($owner, 'group-link'))->toHaveCount(0);

        $log = Environment::app('/t/' . $tenant . '/audit-log?resourceType=identity.group');
        foreach (['create' => 1, 'grant' => 2, 'revoke' => 2, 'delete' => 1] as $action => $count) {
            $owner->goto($log . '&action=' . $action);
            $this->entries($owner, $count);
        }
    }

    private function toast(PageInterface $page, string $text): void
    {
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]')->last())->toContainText($text);
    }
}
