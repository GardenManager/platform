<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Pagination;

use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpaqueCursor::class)]
#[CoversClass(InvalidCursor::class)]
final class OpaqueCursorTest extends TestCase
{
    #[DataProvider('positions')]
    public function testACursorIsBase64UrlWithoutPaddingAndDecodesToItsPosition(string $position, string $cursor): void
    {
        self::assertSame($cursor, OpaqueCursor::encode($position));
        self::assertSame($position, OpaqueCursor::decode($cursor));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function positions(): iterable
    {
        yield 'one byte' => ['a', 'YQ'];
        yield 'two bytes' => ['ab', 'YWI'];
        yield 'three bytes' => ['abc', 'YWJj'];
        yield 'four bytes' => ['abcd', 'YWJjZA'];
        yield 'the digits 62 and 63' => ["\xfb\xff", '-_8'];
        yield 'binary' => ["\x00\xff\x00", 'AP8A'];
        yield 'a direction and a ULID' => ['a01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'YTAxS0NGOFk2SzJWNE45UjdUNVczWDFaMEFC'];
    }

    public function testAnEmptyPositionIsAProgrammingError(): void
    {
        $this->expectException(LogicException::class);
        OpaqueCursor::encode('');
    }

    #[DataProvider('nonCanonicalTexts')]
    public function testAnyTextThatEncodeDoesNotGiveIsAnInvalidCursor(string $cursor): void
    {
        try {
            OpaqueCursor::decode($cursor);
            self::fail(sprintf('"%s" was taken for a cursor.', $cursor));
        } catch (InvalidCursor $problem) {
            self::assertSame(['cursor' => mb_substr($cursor, 0, 64)], $problem->context());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonCanonicalTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'a space' => ['not a cursor'];
        yield 'padded' => ['YQ=='];
        yield 'padded once' => ['YWI='];
        yield 'the standard alphabet' => ['+/8'];
        yield 'a final newline' => ["YQ\n"];
        yield 'a leading newline' => ["\nYQ"];
        yield 'bits after the last byte' => ['YR'];
        yield 'six bits' => ['Y'];
        yield 'five characters' => ['YWJjZ'];
        yield 'a character outside the alphabet' => ['YW*j'];
        yield 'percent-encoded' => ['YQ%3D%3D'];
    }
}
