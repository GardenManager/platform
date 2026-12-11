<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Shell\Infrastructure\Twig;

use GardenManager\Web\Shell\Application\View\NavigationEntry;
use GardenManager\Web\Shell\Infrastructure\Twig\Navigation;
use GardenManager\Web\Tests\Fixture\ExtraNavigation;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A module adds a navigation entry by registering a NavigationContributor, here ExtraNavigation of the tests, without
 * a change to the templates of the shell.
 */
#[CoversClass(Navigation::class)]
#[CoversClass(NavigationEntry::class)]
final class NavigationTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
        ExtraNavigation::reset();
    }

    protected function tearDown(): void
    {
        ExtraNavigation::reset();
        parent::tearDown();
    }

    public function testARegisteredEntryAppearsInTheSidebarByItsOrder(): void
    {
        ExtraNavigation::add(new NavigationEntry(new TranslatableMessage('components.title', domain: 'design_system'), 'design_system_components', 'lucide:sprout', order: 10));
        ExtraNavigation::add(new NavigationEntry(new TranslatableMessage('shell.title', domain: 'design_system'), 'design_system_shell', 'lucide:panel-left', order: -10));

        $entries = $this->navigation();

        self::assertSame([['App shell', '/_components/shell', 'false'], ['Home', '/', 'true'], ['Components', '/_components', 'false']], $entries->each(
            static fn(Crawler $entry): array => [trim($entry->text()), (string) $entry->attr('href'), (string) $entry->attr('data-active')],
        ));
        self::assertSame('Components', $entries->eq(2)->attr('title'));
        self::assertNull($entries->eq(2)->attr('aria-current'));
        self::assertCount(1, $entries->eq(2)->filter('svg'));
    }

    public function testAnEntryIsActiveOnTheRoutesOfItsPrefixes(): void
    {
        ExtraNavigation::add(new NavigationEntry(new TranslatableMessage('components.title', domain: 'design_system'), 'design_system_components', 'lucide:sprout', order: 10, activeRoutePrefixes: ['home_']));

        $entries = $this->navigation();

        self::assertSame(['true', 'true'], $entries->each(static fn(Crawler $entry): string => (string) $entry->attr('data-active')));
        self::assertSame('page', $entries->eq(0)->attr('aria-current'), 'the entry of the page');
        self::assertSame('true', $entries->eq(1)->attr('aria-current'), 'an entry active by a prefix');
    }

    public function testAnEntryWithRouteParametersLinksToTheirUrl(): void
    {
        ExtraNavigation::add(new NavigationEntry(new TranslatableMessage('components.title', domain: 'design_system'), 'design_system_components', 'lucide:sprout', order: 10, routeParameters: ['view' => 'all']));

        self::assertSame('/_components?view=all', $this->navigation()->eq(1)->attr('href'));
    }

    private function navigation(): Crawler
    {
        self::signIn($this->browser);
        self::assertResponseIsSuccessful();

        return $this->browser->getCrawler()->filter('aside[data-test="shell-sidebar"] [data-test="navigation"] a[data-slot="sidebar-menu-button"]');
    }
}
