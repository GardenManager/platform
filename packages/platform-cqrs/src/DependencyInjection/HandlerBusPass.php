<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\DependencyInjection;

use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Fails when a bus other than command.bus handles a Command, or one other than query.bus a Query.
 * A handler without a bus is registered on every bus. Runs after MessengerPass built the handler locators.
 */
final class HandlerBusPass implements CompilerPassInterface
{
    private const array BUS_OF = [Command::class => 'command.bus', Query::class => 'query.bus'];

    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('messenger.bus')) as $bus) {
            $locator = $bus . '.messenger.handlers_locator';
            $handled = $container->hasDefinition($locator) ? $container->getDefinition($locator)->getArgument(0) : [];
            foreach (is_array($handled) ? array_keys($handled) : [] as $message) {
                foreach (self::BUS_OF as $kind => $own) {
                    if ($own !== $bus && is_string($message) && is_a($message, $kind, true)) {
                        throw new LogicException(sprintf(
                            '%s has a handler on %s; a %s is handled on %s only. Set "bus" on its #[AsMessageHandler].',
                            $message,
                            $bus,
                            substr($kind, (int) strrpos($kind, '\\') + 1),
                            $own,
                        ));
                    }
                }
            }
        }
    }
}
