<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Access;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;

/**
 * Two people edit the same group: whoever saves second sees what the first one saved before it is replaced.
 */
final class ConcurrentEditTest extends TenancyTestCase
{
    public function testTheSecondEditorComparesTheSavedValuesBeforeTheyAreReplaced(): void
    {
        [$first, $tenant] = $this->signUp($this->newUser('Robin Example'));
        $first->goto(Environment::app('/t/' . $tenant . '/groups/new'));
        $first->locator('#group_name')->fill('Pruners');
        // Long enough for the HTTP server to compress the answer, which changes its ETag.
        $first->locator('#group_description')->fill(str_repeat('Prune in winter. ', 50));
        $this->testId($first, 'group-submit')->click();
        $this->expect($this->testId($first, 'member-count'))->toHaveExactText('No members');
        $group = $first->url();
        $second = $this->newTabOf($first);
        $second->goto($group . '/edit');
        $first->goto($group . '/edit');

        $first->locator('#group_name')->fill('Orchard');
        $this->testId($first, 'group-submit')->click();
        $first->waitForURL($group);
        $second->locator('#group_name')->fill('Cutters');
        $this->testId($second, 'group-submit')->click();

        $this->expect($this->testId($second, 'form-errors'))->toContainText('Someone else changed this in the meantime.');
        $this->expect($second->locator('#group_name'))->toHaveValue('Cutters');
        $this->expect($this->testId($second, 'saved-value'))->toHaveExactText('Saved value: Orchard');
        self::assertSame([], Accessibility::violations($second));

        $this->testId($second, 'group-submit')->click();
        $second->waitForURL($group);
        $this->expect($second->locator('main h1'))->toHaveExactText('Cutters');
    }
}
