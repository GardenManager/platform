<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Turbo;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\PageMark;

/**
 * The examples of the Turbo demo of web, without login: each changes the page in place.
 */
final class DemoTest extends BrowserTestCase
{
    private const string PAGE = '/_components/turbo';

    public function testAFormRefusedByTheApiShowsItsErrorsInPlace(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app('/_components/form'));
        PageMark::set($page);

        $response = $page->waitForResponse('**/_components/form', [
            'action' => 'document.querySelector(\'[data-test="plant-form"] button[type="submit"]\').click()',
        ]);

        self::assertSame(422, $response->status());
        $this->expect($page->locator('#plant_name_error'))->toHaveExactText('This field is required.');
        $this->expect($page->locator('#plant_name'))->toHaveAttribute('aria-invalid', 'true');
        self::assertSame(Environment::app('/_components/form'), $page->url());
        self::assertTrue(PageMark::isSet($page), 'Turbo rendered the errors without a full page load');
    }

    public function testAFrameEditsThePlantInPlaceAndLeavesWithTop(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);
        $frame = $page->locator('turbo-frame#design-system-turbo-plant');

        $this->testId($frame, 'rename')->click();
        $name = $frame->locator('input#plant_name_name');
        $this->expect($name)->toHaveValue('Basil');
        $name->fill('');
        $frame->locator('button[type="submit"]')->click();
        $this->expect($frame->locator('#plant_name_name_error'))->toHaveExactText('This field is required.');
        $name->fill('Sage');
        $frame->locator('button[type="submit"]')->click();

        $this->expect($this->testId($frame, 'plant-name'))->toHaveExactText('Sage');
        $this->expect($this->testId($page, 'toaster')->locator('[data-test="toast"]'))->toContainText('Renamed to Sage');
        self::assertSame(Environment::app(self::PAGE), $page->url());
        self::assertTrue(PageMark::isSet($page));

        $this->testId($frame, 'all-plants')->click();
        $page->waitForURL(Environment::app('/_components'));
        $this->expect($page->locator('h1'))->toHaveExactText('Components');
    }

    public function testAStreamChangesThreeRegionsOfThePage(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);

        $page->getByRole('button', ['name' => 'Water zone 2'])->click();

        $this->expect($this->testId($page, 'watered'))->toHaveExactText('1 watering');
        $this->expect($this->testId($page, 'watering-log')->locator('li')->first())->toHaveExactText('Zone 2 watered');
        $this->expect($this->testId($page, 'toaster')->locator('[data-test="toast"]'))->toContainText('Zone 2 is watered');
        self::assertSame(Environment::app(self::PAGE), $page->url());
        self::assertTrue(PageMark::isSet($page));
    }

    public function testALiveComponentSortsTheTableInPlace(): void
    {
        $page = $this->newPage();
        $page->goto(Environment::app(self::PAGE));
        PageMark::set($page);
        $table = $this->testId($page, 'turbo-live');
        $this->expect($table->locator('tbody tr')->first())->toContainText('Basil');

        $table->getByRole('link', ['name' => 'Name', 'exact' => true])->click();

        $this->expect($table->locator('tbody tr')->first())->toContainText('Tomato');
        $page->waitForURL(Environment::app(self::PAGE . '?sort=-name'));
        self::assertTrue(PageMark::isSet($page));
    }
}
