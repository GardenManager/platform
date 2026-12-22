<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ParameterNotFound;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\IdCursor;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(IdCursor::class)]
final class IdCursorTest extends TestCase
{
    private const string LIST = 'roles';
    private const string ID = '01KCF8Y6K2V4N9R7T5W3X1Z0AB';

    public function testTheCursorOfTheNextPageNamesTheIdItStartsAfter(): void
    {
        $cursor = IdCursor::after(self::LIST, Ulid::fromString(self::ID));
        $position = IdCursor::decode(self::LIST, $cursor);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $cursor);
        self::assertSame([self::ID, null], [(string) $position->after, $position->before]);
    }

    public function testTheCursorOfThePreviousPageNamesTheIdItEndsBefore(): void
    {
        $position = IdCursor::decode(self::LIST, IdCursor::before(self::LIST, Ulid::fromString(self::ID)));

        self::assertSame([null, self::ID], [$position->after, (string) $position->before]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function strangers(): iterable
    {
        yield 'nothing' => [''];
        yield 'no base64url' => ['not a cursor'];
        yield 'a padded cursor' => [IdCursor::after(self::LIST, Ulid::fromString(self::ID)) . '=='];
        yield 'no ULID' => [OpaqueCursor::encode('roles:a01JABC')];
        yield 'an unknown direction' => [OpaqueCursor::encode('roles:x' . self::ID)];
        yield 'a ULID in lowercase' => [OpaqueCursor::encode('roles:a' . strtolower(self::ID))];
        yield 'no list' => [OpaqueCursor::encode('a' . self::ID)];
        yield 'another list' => [IdCursor::after('tenants', Ulid::fromString(self::ID))];
        yield 'another list with a name as long' => [IdCursor::after('ruler', Ulid::fromString(self::ID))];
    }

    #[DataProvider('strangers')]
    public function testAnyOtherStringIsAnInvalidCursor(string $cursor): void
    {
        try {
            IdCursor::decode(self::LIST, $cursor);
            self::fail(sprintf('"%s" was taken for a cursor.', $cursor));
        } catch (InvalidCursor $problem) {
            self::assertSame(['cursor-invalid', 'Invalid cursor', 400], [$problem->type(), $problem->title(), $problem->status()]);
            self::assertSame(['cursor' => $cursor], $problem->context());
        }
    }

    public function testTheParameterOfAListNamesAPositionOrNone(): void
    {
        $parameter = static fn(mixed $value): QueryParameter => new QueryParameter()->withKey('cursor')->withValue($value);

        self::assertNull(IdCursor::fromParameter(self::LIST, null));
        self::assertNull(IdCursor::fromParameter(self::LIST, $parameter(new ParameterNotFound())));
        self::assertSame(self::ID, (string) IdCursor::fromParameter(self::LIST, $parameter(IdCursor::after(self::LIST, Ulid::fromString(self::ID))))?->after);
        $this->expectException(InvalidCursor::class);
        IdCursor::fromParameter(self::LIST, $parameter(['a', 'b']));
    }
}
