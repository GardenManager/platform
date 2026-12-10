<?php

declare(strict_types=1);

namespace Fixture\Platform\Sample\Tests\Unit\Clock;

use DateTimeImmutable;
use Fixture\Platform\Sample\Clock\FrozenClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FrozenClock::class)]
final class FrozenClockTest extends TestCase
{
    public function testReturnsTheFrozenTime(): void
    {
        $now = new DateTimeImmutable('2026-12-10T12:00:00Z');

        self::assertSame($now, new FrozenClock($now)->now());
    }
}
