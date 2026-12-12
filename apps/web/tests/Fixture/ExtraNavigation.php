<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Throwable;

/**
 * A module of the tests that contributes the entries add() gives it, or throws the failure of fail(); none after
 * reset().
 */
final class ExtraNavigation implements NavigationContributor
{
    /** @var list<NavigationEntry> */
    private static array $entries = [];

    private static ?Throwable $failure = null;

    public static function add(NavigationEntry $entry): void
    {
        self::$entries[] = $entry;
    }

    public static function fail(Throwable $failure): void
    {
        self::$failure = $failure;
    }

    public static function reset(): void
    {
        self::$entries = [];
        self::$failure = null;
    }

    public function entries(): iterable
    {
        return null === self::$failure ? self::$entries : throw self::$failure;
    }
}
