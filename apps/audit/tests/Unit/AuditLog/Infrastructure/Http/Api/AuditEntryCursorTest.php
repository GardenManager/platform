<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Infrastructure\Http\Api;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\AuditEntryCursor;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\InvalidCursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(AuditEntryCursor::class)]
#[CoversClass(InvalidCursor::class)]
final class AuditEntryCursorTest extends TestCase
{
    private const string ENTRY = '01KCF8Y6K2V4N9R7T5W3X1Z0AB';
    private const string TIME = '2026-12-15T10:30:15+00:00';

    public function testTheCursorOfTheNextPageNamesThePlaceOfTheEntryItStartsAfter(): void
    {
        $cursor = AuditEntryCursor::after(self::position());
        $decoded = AuditEntryCursor::decode($cursor);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $cursor);
        self::assertNull($decoded->before);
        self::assertSame([self::TIME, self::ENTRY], [$decoded->after?->occurredAt->format(DATE_RFC3339), (string) $decoded->after?->id]);
    }

    public function testTheCursorOfThePreviousPageNamesThePlaceOfTheEntryItEndsBefore(): void
    {
        $decoded = AuditEntryCursor::decode(AuditEntryCursor::before(self::position()));

        self::assertNull($decoded->after);
        self::assertSame([self::TIME, self::ENTRY], [$decoded->before?->occurredAt->format(DATE_RFC3339), (string) $decoded->before?->id]);
    }

    public function testTheLastSecondOf9999IsATimeOfACursor(): void
    {
        $position = new AuditEntryPosition(new DateTimeImmutable('9999-12-31T23:59:59Z'), Ulid::fromString(self::ENTRY));

        self::assertSame('9999-12-31T23:59:59+00:00', AuditEntryCursor::decode(AuditEntryCursor::after($position))->after?->occurredAt->format(DATE_RFC3339));
    }

    public function testTheTimeOfACursorIsTheInstantWhateverTheZoneOfThePosition(): void
    {
        $position = new AuditEntryPosition(new DateTimeImmutable('2026-12-15T12:30:15+02:00'), Ulid::fromString(self::ENTRY));

        self::assertSame(AuditEntryCursor::after(self::position()), AuditEntryCursor::after($position));
    }

    #[DataProvider('otherStrings')]
    public function testAnyOtherStringIsAnInvalidCursor(string $cursor): void
    {
        try {
            AuditEntryCursor::decode($cursor);
            self::fail(sprintf('"%s" was taken for a cursor.', $cursor));
        } catch (InvalidCursor $problem) {
            self::assertSame(['cursor-invalid', 'Invalid cursor', 400], [$problem->type(), $problem->title(), $problem->status()]);
            self::assertSame(['cursor' => mb_substr($cursor, 0, 64)], $problem->context());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherStrings(): iterable
    {
        $time = (string) new DateTimeImmutable(self::TIME)->getTimestamp();
        yield 'empty' => [''];
        yield 'no base64url' => ['not a cursor'];
        yield 'padded' => [self::encode('a' . $time . '.' . self::ENTRY) . '=='];
        yield 'another direction' => [self::encode('c' . $time . '.' . self::ENTRY)];
        yield 'a tenant cursor of identity' => [self::encode('a' . self::ENTRY)];
        yield 'a time with a leading zero' => [self::encode('a0' . $time . '.' . self::ENTRY)];
        yield 'a time that is no number' => [self::encode('a' . self::TIME . '.' . self::ENTRY)];
        yield 'an id in lower case' => [self::encode('a' . $time . '.' . strtolower(self::ENTRY))];
        yield 'an id that is no ULID' => [self::encode('a' . $time . '.' . '81KCF8Y6K2V4N9R7T5W3X1Z0AB')];
        yield 'a time before 1970' => [self::encode('a-' . $time . '.' . self::ENTRY)];
        yield 'a time after 9999' => [self::encode('a253402300800.' . self::ENTRY)];
        yield 'something after the id' => [self::encode('a' . $time . '.' . self::ENTRY . '.')];
    }

    private static function position(): AuditEntryPosition
    {
        return new AuditEntryPosition(new DateTimeImmutable(self::TIME), Ulid::fromString(self::ENTRY));
    }

    private static function encode(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }
}
