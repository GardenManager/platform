<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Fixture\Artifacts;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;

/**
 * A test that passes with a page open, run by ArtifactsTest only.
 */
final class PassingPageTest extends BrowserTestCase
{
    public function testPasses(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());

        $this->expect($page->locator('body'))->toBeVisible();
    }
}
