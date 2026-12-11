<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\DesignSystem\Application\View;

use GardenManager\Web\DesignSystem\Application\View\Sort;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Sort::class)]
final class SortTest extends TestCase
{
    public function testAMinusSignBeforeTheColumnIsTheDescendingOrder(): void
    {
        self::assertEquals(new Sort('name'), Sort::parse('name'));
        self::assertEquals(new Sort('plantedOn', descending: true), Sort::parse('-plantedOn'));
        self::assertSame('-plantedOn', new Sort('plantedOn', descending: true)->value());
        self::assertSame('name', new Sort('name')->value());
    }

    public function testAnEmptyValueIsNoOrder(): void
    {
        self::assertNull(Sort::parse(null));
        self::assertNull(Sort::parse(''));
        self::assertNull(Sort::parse('-'));
    }

    public function testAClickOnTheSortedColumnTurnsItsDirectionAndOnAnotherSortsItAscending(): void
    {
        self::assertEquals(new Sort('name', descending: true), new Sort('name')->by('name'));
        self::assertEquals(new Sort('name'), new Sort('name', descending: true)->by('name'));
        self::assertEquals(new Sort('zone'), new Sort('name', descending: true)->by('zone'));
    }
}
