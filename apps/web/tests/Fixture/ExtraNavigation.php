<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;

/**
 * A module of the tests that contributes the entries add() gives it, none after reset().
 */
final class ExtraNavigation implements NavigationContributor
{
    /** @var list<NavigationEntry> */
    private static array $entries = [];

    public static function add(NavigationEntry $entry): void
    {
        self::$entries[] = $entry;
    }

    public static function reset(): void
    {
        self::$entries = [];
    }

    public function entries(): iterable
    {
        return self::$entries;
    }
}
