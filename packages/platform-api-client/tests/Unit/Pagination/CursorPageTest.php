<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit\Pagination;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CursorPage::class)]
final class CursorPageTest extends TestCase
{
    public function testKeepsTheItemsInOrderAndTheCursors(): void
    {
        $page = CursorPage::fromMembers([
            'items' => [['id' => '01JF', 'name' => 'Tomato'], ['id' => '01JG', 'name' => 'Basil'], []],
            'next' => 'after-basil',
            'previous' => 'before-tomato',
        ]);

        self::assertEquals(new CursorPage([['id' => '01JF', 'name' => 'Tomato'], ['id' => '01JG', 'name' => 'Basil'], []], 'after-basil', 'before-tomato'), $page);
    }

    public function testAMissingNullOrEmptyCursorIsNoPage(): void
    {
        self::assertEquals(new CursorPage([]), CursorPage::fromMembers(['items' => []]));
        self::assertEquals(new CursorPage([]), CursorPage::fromMembers(['items' => [], 'next' => null, 'previous' => '']));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function noPages(): iterable
    {
        yield 'without items' => [['next' => 'c2']];
        yield 'items that are an object' => [['items' => ['first' => ['name' => 'Tomato']]]];
        yield 'an item that is a list' => [['items' => [['Tomato', 'Basil']]]];
        yield 'an item that is a string' => [['items' => ['Tomato']]];
        yield 'a cursor that is a number' => [['items' => [], 'next' => 2]];
        yield 'a cursor that is an object' => [['items' => [], 'previous' => ['after' => 'c1']]];
    }

    /**
     * @param array<array-key, mixed> $members
     */
    #[DataProvider('noPages')]
    public function testAnObjectOfAnotherShapeIsNoPage(array $members): void
    {
        self::assertNull(CursorPage::fromMembers($members));
    }
}
