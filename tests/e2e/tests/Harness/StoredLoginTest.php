<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Harness;

use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\TestUser;

final class StoredLoginTest extends BrowserTestCase
{
    public function testALaterPageOfTheUserOpensWebWithoutTheProvider(): void
    {
        $this->newPage(TestUser::Alice);

        $page = $this->newPage(TestUser::Alice);
        $response = $page->goto(Environment::app());

        self::assertNotNull($response);
        self::assertSame(200, $response->status());
        self::assertNull($response->request()->redirectedFrom(), 'web answered the stored login without a redirect');
        $this->expect($this->testId($page, 'user-name'))->toHaveExactText(TestUser::Alice->displayName());
    }

    public function testAPageWithoutAUserHasNoLogin(): void
    {
        $this->newPage(TestUser::Alice);

        $page = $this->newPage();
        $page->goto(Environment::app());

        self::assertStringStartsWith(Environment::provider(), $page->url());
    }
}
