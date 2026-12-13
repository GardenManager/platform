<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\InvalidCursor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\TenantCursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantCursor::class)]
#[CoversClass(InvalidCursor::class)]
final class TenantCursorTest extends TestCase
{
    private const string TENANT = '01KCF8Y6K2V4N9R7T5W3X1Z0AB';

    public function testTheCursorOfTheNextPageNamesTheTenantItStartsAfter(): void
    {
        $cursor = TenantCursor::after(Ulid::fromString(self::TENANT));
        $position = TenantCursor::decode($cursor);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $cursor);
        self::assertSame([self::TENANT, null], [(string) $position->after, $position->before]);
    }

    public function testTheCursorOfThePreviousPageNamesTheTenantItEndsBefore(): void
    {
        $position = TenantCursor::decode(TenantCursor::before(Ulid::fromString(self::TENANT)));

        self::assertSame([null, self::TENANT], [$position->after, (string) $position->before]);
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
            TenantCursor::decode($cursor);
            self::fail(sprintf('"%s" was taken for a cursor.', $cursor));
        } catch (InvalidCursor $problem) {
            self::assertSame(['cursor-invalid', 'Invalid cursor', 400], [$problem->type(), $problem->title(), $problem->status()]);
            self::assertSame(['cursor' => $cursor], $problem->context());
        }
    }
}
