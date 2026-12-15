<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Relay;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Messaging\Relay\RelayOptions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Backlog::class)]
#[CoversClass(RelayOptions::class)]
final class BacklogTest extends TestCase
{
    public function testTheLagIsTheAgeOfTheOldestEventAndZeroWithoutOne(): void
    {
        $now = new DateTimeImmutable('2026-12-15 10:00:02.250');

        self::assertSame(2.25, new Backlog(3, new DateTimeImmutable('2026-12-15 10:00:00'))->lag($now));
        self::assertSame(0.0, new Backlog(0, null)->lag($now));
        self::assertSame(0.0, new Backlog(1, new DateTimeImmutable('2026-12-15 10:00:03'))->lag($now));
    }

    public function testEveryRelayOptionMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Every option of the relay must be positive.');

        new RelayOptions(shutdownTimeout: 0);
    }
}
