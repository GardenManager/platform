<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use Playwright\Page\PageInterface;

/**
 * Two tabs of one session on two tenants: each form submits to the tenant of its own URL, whichever tenant the
 * other tab opened last.
 */
final class TwoTabsTest extends TenancyTestCase
{
    public function testTabsOnTwoTenantsSubmittingAlternatelyEachRenameTheirOwnTenant(): void
    {
        [$first, $personal] = $this->signUp($this->newUser('Alex Example'));
        $allotments = $this->createTenant($first, 'Riverside Allotments', 'Allotment East');
        $first->goto(Environment::app('/t/' . $personal . '/settings'));
        $second = $this->newTabOf($first);
        $second->goto(Environment::app('/t/' . $allotments . '/settings'));
        self::assertSame([], Accessibility::violations($second));

        foreach ([[$first, 'Personal 1'], [$second, 'Allotment 1'], [$first, 'Personal 2'], [$second, 'Allotment 2']] as [$tab, $name]) {
            $this->rename($tab, $name);
        }

        $first->goto(Environment::app('/'));
        $this->expect($this->testId($first, 'tenant-link'))->toHaveCount(2);
        $this->expect($first->locator(sprintf('a[data-test="tenant-link"][href="/t/%s"]', $personal)))->toHaveExactText('Personal 2');
        $this->expect($first->locator(sprintf('a[data-test="tenant-link"][href="/t/%s"]', $allotments)))->toHaveExactText('Allotment 2');
    }

    private function rename(PageInterface $tab, string $name): void
    {
        $tab->locator('#tenant_name')->fill($name);
        $this->testId($tab, 'rename-form')->locator('button[type="submit"]')->click();
        $this->expect($this->testId($tab, 'toaster')->locator('[data-slot="toast"]')->last())->toContainText('The tenant was renamed.');
        $this->expect($tab->locator('#tenant_name'))->toHaveValue($name);
        $this->expect($this->testId($tab, 'current-tenant'))->toHaveExactText($name);
    }
}
