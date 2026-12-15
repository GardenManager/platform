<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Relay;

use GardenManager\Platform\Messaging\Relay\OutboxRelayCommand;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RelayKernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;

#[CoversNothing]
final class RelayKernelTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['KAFKA_BROKERS'] = 'kafka:9092';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['KAFKA_BROKERS']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheKernelOfTheRelayCheckHasALazyRelayCommand(bool $killBeforeMark): void
    {
        $kernel = new RelayKernel($killBeforeMark);
        try {
            $command = new Application($kernel)->find(OutboxRelayCommand::NAME);

            self::assertInstanceOf(LazyCommand::class, $command);
            self::assertSame(OutboxRelayCommand::DESCRIPTION, $command->getDescription());
            self::assertInstanceOf(OutboxRelayCommand::class, $command->getCommand());
        } finally {
            $kernel->shutdown();
        }
    }
}
