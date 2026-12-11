<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Shell\Application\View;

use GardenManager\Web\Shell\Application\View\NavigationEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

#[CoversClass(NavigationEntry::class)]
final class NavigationEntryTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function routes(): iterable
    {
        yield 'its route' => ['plant_list', true];
        yield 'a route of a prefix' => ['plant_detail', true];
        yield 'a route of another prefix' => ['plantation_list', true];
        yield 'another route' => ['garden_list', false];
        yield 'a route that only contains a prefix' => ['my_plant_detail', false];
        yield 'no route' => [null, false];
    }

    #[DataProvider('routes')]
    public function testAnEntryIsActiveOnItsRouteAndTheRoutesOfItsPrefixes(?string $route, bool $active): void
    {
        $entry = new NavigationEntry(new TranslatableMessage('plant.navigation.list'), 'plant_list', 'lucide:sprout', activeRoutePrefixes: ['plant_', 'plantation_']);

        self::assertSame($active, $entry->isActiveFor($route));
    }

    public function testWithoutPrefixesOnlyItsRouteIsActive(): void
    {
        $entry = new NavigationEntry(new TranslatableMessage('plant.navigation.list'), 'plant_list', 'lucide:sprout');

        self::assertTrue($entry->isActiveFor('plant_list'));
        self::assertFalse($entry->isActiveFor('plant_list_archived'));
    }
}
