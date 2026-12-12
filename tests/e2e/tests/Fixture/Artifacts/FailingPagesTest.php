<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Fixture\Artifacts;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;

/**
 * Tests that do not pass with a page open, run by ArtifactsTest only.
 */
final class FailingPagesTest extends BrowserTestCase
{
    public function testAnExpectationOfPlaywrightFails(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());

        $this->expect($this->testId($page, 'no-such-element'))->withTimeout(500)->toBeVisible();
    }

    public function testAnAssertionOfPhpunitFails(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());

        self::fail('the fixture fails');
    }

    public function testAnExceptionEndsTheTest(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());

        throw new \RuntimeException('the fixture throws');
    }
}
