<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ParameterNotFound;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\IdCursor;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(IdCursor::class)]
final class IdCursorTest extends TestCase
{
    private const string ID = '01KCF8Y6K2V4N9R7T5W3X1Z0AB';

    public function testTheCursorOfTheNextPageNamesTheIdItStartsAfter(): void
    {
        $cursor = IdCursor::after(Ulid::fromString(self::ID));
        $position = IdCursor::decode($cursor);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $cursor);
        self::assertSame([self::ID, null], [(string) $position->after, $position->before]);
    }

    public function testTheCursorOfThePreviousPageNamesTheIdItEndsBefore(): void
    {
        $position = IdCursor::decode(IdCursor::before(Ulid::fromString(self::ID)));

        self::assertSame([null, self::ID], [$position->after, (string) $position->before]);
    }

    #[TestWith([''])]
    #[TestWith(['not a cursor'])]
    #[TestWith(['YTAxSkFCQw'])]
    #[TestWith(['eDAxS0NGOFk2SzJWNE45UjdUNVczWDFaMEFC'])]
    #[TestWith(['YTAxa2NmOHk2azJ2NG45cjd0NXczeDF6MGFi'])]
    #[TestWith(['YTAxS0NGOFk2SzJWNE45UjdUNVczWDFaMEFC=='])]
    public function testAnyOtherStringIsAnInvalidCursor(string $cursor): void
    {
        try {
            IdCursor::decode($cursor);
            self::fail(sprintf('"%s" was taken for a cursor.', $cursor));
        } catch (InvalidCursor $problem) {
            self::assertSame(['cursor-invalid', 'Invalid cursor', 400], [$problem->type(), $problem->title(), $problem->status()]);
            self::assertSame(['cursor' => $cursor], $problem->context());
        }
    }

    public function testTheParameterOfAListNamesAPositionOrNone(): void
    {
        $parameter = static fn(mixed $value): QueryParameter => new QueryParameter()->withKey('cursor')->withValue($value);

        self::assertNull(IdCursor::fromParameter(null));
        self::assertNull(IdCursor::fromParameter($parameter(new ParameterNotFound())));
        self::assertSame(self::ID, (string) IdCursor::fromParameter($parameter(IdCursor::after(Ulid::fromString(self::ID))))?->after);
        $this->expectException(InvalidCursor::class);
        IdCursor::fromParameter($parameter(['a', 'b']));
    }
}
