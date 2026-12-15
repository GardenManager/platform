<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuditEntryFilter::class)]
final class AuditEntryFilterTest extends TestCase
{
    public function testATimeRangeMayBeOpenOnEitherSide(): void
    {
        $instant = new DateTimeImmutable('2026-12-15T10:00:00Z');

        self::assertSame($instant, new AuditEntryFilter(from: $instant)->from);
        self::assertSame($instant, new AuditEntryFilter(to: $instant)->to);
    }

    #[TestWith(['2026-12-15T10:00:00Z'])]
    #[TestWith(['2026-12-15T09:59:59Z'])]
    #[TestWith(['2026-12-15T11:00:00+01:00'])]
    public function testATimeRangeEndsAfterItStarts(string $to): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuditEntryFilter(from: new DateTimeImmutable('2026-12-15T10:00:00Z'), to: new DateTimeImmutable($to));
    }
}
