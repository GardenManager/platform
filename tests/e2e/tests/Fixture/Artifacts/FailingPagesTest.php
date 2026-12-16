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
    public const string CONSOLE_LINE = 'a line of the fixture';
    public const string KEPT_FILE = 'kept.json';
    public const string KEPT_CONTENT = '{"kept":"the last content"}';

    public function testAnExpectationOfPlaywrightFails(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());
        $page->evaluate(sprintf('console.log(%s)', json_encode(self::CONSOLE_LINE, JSON_THROW_ON_ERROR)));

        $this->expect($this->testId($page, 'no-such-element'))->withTimeout(500)->toBeVisible();
    }

    public function testAnAssertionOfPhpunitFails(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());
        $page->evaluate(sprintf('console.log(%s)', json_encode(self::CONSOLE_LINE, JSON_THROW_ON_ERROR)));
        $this->keepOnFailure(self::KEPT_FILE, '{"kept":"the first content"}');
        $this->keepOnFailure(self::KEPT_FILE, self::KEPT_CONTENT);

        self::fail('the fixture fails');
    }

    public function testAnExceptionEndsTheTest(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app());
        $page->evaluate(sprintf('console.log(%s)', json_encode(self::CONSOLE_LINE, JSON_THROW_ON_ERROR)));

        throw new \RuntimeException('the fixture throws');
    }
}
