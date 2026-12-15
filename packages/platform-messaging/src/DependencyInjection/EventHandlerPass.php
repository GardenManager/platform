<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DependencyInjection;

use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Contract\EventSchema;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Refuses to build a container with an event handler that names no type, a second handler of a type, or a handler of
 * a type the consumer cannot receive: one without a schema in the contracts, or one on a topic the consumer does not
 * read.
 */
final readonly class EventHandlerPass implements CompilerPassInterface
{
    public const string CONTRACTS = '.platform_messaging.contracts';
    public const string CATALOG = '.platform_messaging.catalog';
    public const string CONSUMED = '.platform_messaging.consumer.topics';

    public function process(ContainerBuilder $container): void
    {
        $handlers = [];
        foreach ($container->findTaggedServiceIds(EventHandlers::TAG) as $id => $tags) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
            if (!is_string($class) || !is_a($class, EventHandler::class, true)) {
                throw new LogicException(sprintf('The event handler "%s" does not implement %s.', $id, EventHandler::class));
            }
            foreach ($tags as $attributes) {
                $type = is_array($attributes) ? $attributes['type'] ?? null : null;
                if (!is_string($type) || '' === $type) {
                    throw new LogicException(sprintf('The event handler "%s" names no event type.', $id));
                }
                if (isset($handlers[$type])) {
                    throw new LogicException(sprintf('The event type "%s" has two handlers, "%s" and "%s".', $type, $handlers[$type], $id));
                }
                $handlers[$type] = $id;
            }
        }
        if (!$container->hasParameter(self::CONSUMED)) {
            return;
        }

        $contracts = $container->getParameter(self::CONTRACTS);
        $catalog = $container->getParameter(self::CATALOG);
        $consumed = $container->getParameter(self::CONSUMED);
        if (!is_string($contracts) || !is_array($catalog) || !is_array($consumed)) {
            throw new LogicException('The consumer of platform_messaging lacks its contracts or topics.');
        }
        foreach ($handlers as $type => $id) {
            if (!is_file(EventSchema::file($contracts, $type))) {
                throw new LogicException(sprintf('The event handler "%s" takes %s, which has no schema in %s.', $id, $type, $contracts));
            }
            $topic = $catalog[$type] ?? null;
            if (!is_string($topic) || !in_array($topic, $consumed, true)) {
                throw new LogicException(sprintf('The event handler "%s" takes %s, which no topic the consumer reads carries; it reads %s.', $id, $type, implode(', ', array_filter($consumed, is_string(...)))));
            }
        }
    }
}
