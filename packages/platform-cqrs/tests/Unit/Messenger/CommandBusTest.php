<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Messenger;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Uid\Ulid;

#[CoversClass(CommandBus::class)]
final class CommandBusTest extends TestCase
{
    public function testDispatchesTheCommandOnItsBus(): void
    {
        $handled = [];
        $command = new RecordProbeCommand(Principal::service('identity'), new Ulid(), 'note');
        $bus = new CommandBus(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            RecordProbeCommand::class => [static function (RecordProbeCommand $command) use (&$handled): void {
                $handled[] = $command;
            }],
        ]))]));

        $bus->dispatch($command);

        self::assertSame([$command], $handled);
    }
}
