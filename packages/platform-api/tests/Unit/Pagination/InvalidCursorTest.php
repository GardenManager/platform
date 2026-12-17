<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Pagination;

use GardenManager\Platform\Api\Pagination\InvalidCursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InvalidCursor::class)]
final class InvalidCursorTest extends TestCase
{
    public function testItIsTheBadRequestProblemCursorInvalid(): void
    {
        $problem = InvalidCursor::of('garbage');

        self::assertSame(
            ['cursor-invalid', 'Invalid cursor', 400, 'The cursor is not one that this list gave; start again from the first page.'],
            [$problem->type(), $problem->title(), $problem->status(), $problem->getMessage()],
        );
    }

    public function testItLogsTheFirst64CharactersOfTheCursor(): void
    {
        self::assertSame(['cursor' => 'garbage'], InvalidCursor::of('garbage')->context());
        self::assertSame(['cursor' => str_repeat('é', 64)], InvalidCursor::of(str_repeat('é', 65))->context());
    }

    public function testTheDetailNamesNoPartOfTheCursor(): void
    {
        self::assertStringNotContainsString('garbage', InvalidCursor::of('garbage')->getMessage());
    }
}
