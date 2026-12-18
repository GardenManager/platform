<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Outage;

use GardenManager\Platform\Messaging\Outage\DatabaseOutage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(DatabaseOutage::class)]
final class DatabaseOutageTest extends TestCase
{
    private MockClock $clock;
    private DatabaseOutage $outage;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-18 10:00:00');
        $this->outage = new DatabaseOutage($this->clock);
    }

    public function testOnlyTheFirstFailedAttemptBeginsTheOutage(): void
    {
        self::assertFalse($this->outage->ongoing());

        self::assertTrue($this->outage->failed());
        $this->clock->sleep(1);

        self::assertFalse($this->outage->failed());
        self::assertTrue($this->outage->ongoing());
    }

    public function testAReminderIsDueOnceAMinuteAfterTheOutageBegan(): void
    {
        $this->outage->failed();
        $reminders = [];
        for ($second = 1; $second <= 150; ++$second) {
            $this->clock->sleep(1);
            $this->outage->failed();
            $reminders[] = $this->outage->reminder();
        }

        self::assertSame([60.0, 120.0], array_values(array_filter($reminders, static fn(?float $seconds): bool => null !== $seconds)));
    }

    public function testTheEndTellsHowLongTheOutageLastedOnce(): void
    {
        $this->outage->failed();
        $this->clock->sleep(30.25);

        self::assertSame(30.3, $this->outage->ended());
        self::assertFalse($this->outage->ongoing());
        self::assertNull($this->outage->ended());
        self::assertNull($this->outage->reminder());
    }

    public function testNothingEndsWithoutAnOutage(): void
    {
        self::assertNull($this->outage->ended());
        self::assertNull($this->outage->reminder());
    }

    public function testAnOutageAfterAnEndBeginsAgainWithItsOwnReminders(): void
    {
        $this->outage->failed();
        $this->clock->sleep(50);
        $this->outage->ended();

        self::assertTrue($this->outage->failed());
        $this->clock->sleep(30);
        self::assertNull($this->outage->reminder());
        $this->clock->sleep(30);
        self::assertSame(60.0, $this->outage->reminder());
    }

    public function testResetForgetsTheOutage(): void
    {
        $this->outage->failed();

        $this->outage->reset();

        self::assertFalse($this->outage->ongoing());
        self::assertNull($this->outage->ended());
        self::assertTrue($this->outage->failed());
    }
}
