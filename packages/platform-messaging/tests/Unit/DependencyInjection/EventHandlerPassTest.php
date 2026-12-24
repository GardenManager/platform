<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\DependencyInjection;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\DependencyInjection\EventHandlerPass;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\NoHandler;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(EventHandlerPass::class)]
final class EventHandlerPassTest extends TestCase
{
    public function testAHandlerOfATypeOnATopicOfTheConsumerPasses(): void
    {
        $container = $this->consumer(['audit.events.v1']);
        $this->handler($container, 'sample', 'audit.sample.recorded.v1');

        new EventHandlerPass()->process($container);

        self::assertTrue($container->hasDefinition('sample'));
    }

    public function testAHandlerTakesTheEventsOfEachTypeItsAttributesName(): void
    {
        $handler = new #[AsEventHandler('audit.data.changed.v1')] #[AsEventHandler('audit.cell-data.changed.v1')] class implements EventHandler {
            public function handle(ConsumedEvent $event): void {}
        };
        $types = array_map(static fn(ReflectionAttribute $attribute): string => $attribute->newInstance()->type, new ReflectionClass($handler)->getAttributes(AsEventHandler::class));
        $container = $this->consumer(['audit.events.v1']);
        $container->setParameter(EventHandlerPass::CATALOG, array_fill_keys($types, 'audit.events.v1'));
        $definition = $container->register('sample', $handler::class);
        foreach ($types as $type) {
            $definition->addTag(EventHandlers::TAG, ['type' => $type]);
        }

        new EventHandlerPass()->process($container);

        self::assertSame(['audit.data.changed.v1', 'audit.cell-data.changed.v1'], $types);
    }

    public function testWithoutTheConsumerAnyTypeOfOneHandlerPasses(): void
    {
        $container = new ContainerBuilder();
        $this->handler($container, 'sample', 'audit.unknown.thing.v1');

        new EventHandlerPass()->process($container);

        self::assertTrue($container->hasDefinition('sample'));
    }

    public function testASecondHandlerOfATypeStopsTheContainer(): void
    {
        $container = new ContainerBuilder();
        $this->handler($container, 'one', 'audit.sample.recorded.v1');
        $this->handler($container, 'two', 'audit.sample.recorded.v1');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The event type "audit.sample.recorded.v1" has two handlers, "one" and "two".');

        new EventHandlerPass()->process($container);
    }

    public function testAHandlerWithoutATypeStopsTheContainer(): void
    {
        $container = new ContainerBuilder();
        $container->register('sample', NoHandler::class)->addTag(EventHandlers::TAG);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The event handler "sample" names no event type.');

        new EventHandlerPass()->process($container);
    }

    public function testAServiceThatIsNoEventHandlerStopsTheContainer(): void
    {
        $container = new ContainerBuilder();
        $container->register('sample', stdClass::class)->addTag(EventHandlers::TAG, ['type' => 'audit.sample.recorded.v1']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('does not implement');

        new EventHandlerPass()->process($container);
    }

    public function testATypeWithoutASchemaStopsTheContainer(): void
    {
        $container = $this->consumer(['audit.events.v1']);
        $this->handler($container, 'sample', 'audit.sample.archived.v1');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('takes audit.sample.archived.v1, which has no schema');

        new EventHandlerPass()->process($container);
    }

    public function testATypeOnATopicTheConsumerDoesNotReadStopsTheContainer(): void
    {
        $container = $this->consumer(['audit.records.v1']);
        $this->handler($container, 'sample', 'audit.sample.recorded.v1');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('which no topic the consumer reads carries; it reads audit.records.v1');

        new EventHandlerPass()->process($container);
    }

    /**
     * @param list<string> $topics
     */
    private function consumer(array $topics): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(EventHandlerPass::CONTRACTS, dirname(__DIR__, 5) . '/contracts/events');
        $container->setParameter(EventHandlerPass::CATALOG, ['audit.sample.recorded.v1' => 'audit.events.v1']);
        $container->setParameter(EventHandlerPass::CONSUMED, $topics);

        return $container;
    }

    private function handler(ContainerBuilder $container, string $id, string $type): void
    {
        $container->register($id, NoHandler::class)->addTag(EventHandlers::TAG, ['type' => $type]);
    }
}
