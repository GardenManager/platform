<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Relay;

use GardenManager\Platform\Messaging\Relay\OutboxRelayCommand;
use GardenManager\Platform\Messaging\Relay\Relay;
use GardenManager\Platform\Messaging\Relay\RelayMetrics;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\InMemoryOutbox;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\ScriptedLock;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\ScriptedPublisher;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(OutboxRelayCommand::class)]
final class OutboxRelayCommandTest extends TestCase
{
    public function testSigtermAndSigintStopTheRelayWithoutEndingTheCommand(): void
    {
        $clock = new MockClock();
        $lock = new ScriptedLock();
        $outbox = new InMemoryOutbox();
        $relay = new Relay($lock, $outbox, new ScriptedPublisher($clock), new RelayMetrics(new NoopMeterProvider()), $clock, new RecordingLogger());
        $command = new OutboxRelayCommand($relay);
        $outbox->beforeRead = static function () use ($command): void {
            self::assertFalse($command->handleSignal(SIGTERM));
        };

        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertSame([SIGTERM, SIGINT], $command->getSubscribedSignals());
        self::assertSame('outbox:relay', $command->getName());
        self::assertSame(1, $lock->releases);
    }
}
