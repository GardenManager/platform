<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\AuditLog;

use GardenManager\E2e\Accessibility;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use Playwright\Page\PageInterface;

/**
 * The switches of a user between two tenants in the audit log of the tenant entered, from web through the outbox of
 * identity and Kafka to the page of web.
 */
final class TenantSwitchEntriesTest extends TenancyTestCase
{
    public function testEachSwitchIsOneEntryOfTheTenantEnteredInTheTraceOfThePageOpened(): void
    {
        [$page, $personal] = $this->signUp($this->newUser('Sasha Example'));
        $allotments = $this->createTenant($page, 'Riverside Allotments', 'Allotment East');
        $this->switchTo($page, $personal, 'Sasha Example');
        $page->goto(Environment::app('/t/' . $personal . '/settings'));
        $page->goto(Environment::app('/t/' . $personal . '/members'));
        $page->reload();

        $log = Environment::app('/t/' . $personal . '/audit-log');
        $page->goto($log);
        $this->entries($page, 10);
        $this->expect($page->locator('[data-test="entry-action"][data-action="tenant-switch"]'))->toHaveCount(0);
        $page->locator('#kind')->selectOption('authentication');
        $this->testId($page, 'audit-log-filter')->click();
        $page->waitForURL($log . '?kind=authentication');
        $this->entries($page, 2);
        $this->assertSwitches($page, $personal, 2);
        self::assertSame([], Accessibility::violations($page));

        $page->goto(Environment::app('/t/' . $allotments));
        $page->goto(Environment::app('/t/' . $allotments . '/audit-log?action=tenant-switch'));
        $this->entries($page, 2);
        $this->assertSwitches($page, $allotments, 2);

        $trace = $page->locator('[data-test="entry-trace"]')->first()->getAttribute('data-trace-id');
        self::assertIsString($trace);
        self::assertSame('/t/' . $allotments, $this->requestOfWeb($trace));
    }

    private function switchTo(PageInterface $page, string $tenant, string $name): void
    {
        $this->testId($page, 'tenant-switcher-trigger')->click();
        $this->testId($page, 'tenant-switcher')->getByRole('menuitem', ['name' => $name])->click();
        $page->waitForURL(Environment::app('/t/' . $tenant));
        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText($name);
    }

    /**
     * Expects the log that $page shows to hold $count entries, each a switch of the signed-in user to $tenant.
     */
    private function assertSwitches(PageInterface $page, string $tenant, int $count): void
    {
        $this->expect($page->locator('[data-entry-id]'))->toHaveCount($count);
        foreach (['entry-actor' => 'You', 'entry-action' => 'Switched to this tenant', 'entry-resource-id' => $tenant] as $mark => $text) {
            self::assertSame(array_fill(0, $count, $text), $page->locator(sprintf('[data-test="%s"]', $mark))->evaluateAll('cells => cells.map(cell => cell.textContent.trim())'));
        }
    }
}
