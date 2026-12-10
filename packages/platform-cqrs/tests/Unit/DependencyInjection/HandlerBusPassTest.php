<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\DependencyInjection;

use GardenManager\Platform\Cqrs\DependencyInjection\HandlerBusPass;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;

#[CoversClass(HandlerBusPass::class)]
final class HandlerBusPassTest extends TestCase
{
    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function misplacedHandlers(): iterable
    {
        yield 'command on another bus' => ['event.bus', RecordProbeCommand::class];
        yield 'query on another bus' => ['event.bus', CountProbesQuery::class];
        yield 'query on the command bus' => ['command.bus', CountProbesQuery::class];
        yield 'command on the query bus' => ['query.bus', RecordProbeCommand::class];
    }

    #[DataProvider('misplacedHandlers')]
    public function testRefusesAHandlerOnTheWrongBus(string $bus, string $message): void
    {
        $this->expectException(LogicException::class);
        new HandlerBusPass()->process($this->container([$bus => [$message]]));
    }

    public function testAcceptsHandlersOnTheirOwnBuses(): void
    {
        $container = $this->container([
            'command.bus' => [RecordProbeCommand::class],
            'query.bus' => [CountProbesQuery::class],
            'event.bus' => [stdClass::class, '*'],
        ]);

        new HandlerBusPass()->process($container);

        self::assertTrue($container->hasDefinition('event.bus.messenger.handlers_locator'));
    }

    /**
     * @param array<string, list<string>> $handled
     */
    private function container(array $handled): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach ($handled as $bus => $messages) {
            $container->register($bus, MessageBus::class)->addTag('messenger.bus');
            $container->register($bus . '.messenger.handlers_locator', HandlersLocator::class)
                ->setArgument(0, array_fill_keys($messages, []));
        }

        return $container;
    }
}
