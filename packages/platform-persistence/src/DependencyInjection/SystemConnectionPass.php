<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\DependencyInjection;

use GardenManager\Platform\Persistence\Exception\SystemConnectionInRequestHandler;
use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Refuses to build a container in which a request or event handler reaches the system connection: a controller, an
 * argument of a controller action, an API Platform provider or processor, a handler of the command or query bus, or
 * a handler of consumed events. It follows every reference of a tagged handler, lazy ones included, every service of a
 * service locator on the way, and the eager references of any other service, an argument of a controller action
 * included: its arguments, method calls, properties, factory and configurator, but not a service closure or a tagged
 * iterator.
 */
final class SystemConnectionPass implements CompilerPassInterface
{
    private const array HANDLER_TAGS = [
        'controller.service_arguments' => 'The request handler "%s"',
        'api_platform.state_provider' => 'The request handler "%s"',
        'api_platform.state_processor' => 'The request handler "%s"',
        'platform_messaging.event_handler' => 'The event handler "%s"',
    ];
    private const string MESSAGE_HANDLER_TAG = 'messenger.message_handler';
    /**
     * The buses of platform-cqrs, which handle the commands and queries of a request.
     */
    private const array REQUEST_BUSES = ['command.bus', 'query.bus'];
    private const string CONTROLLER_LOCATOR = 'argument_resolver.controller_locator';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(SystemConnection::class)) {
            return;
        }
        $target = $this->resolve($container, SystemConnection::class);
        foreach ($this->handlers($container) as $handler => [$description, $lazy]) {
            $path = $this->path($container, $handler, $target, $lazy);
            if (null !== $path) {
                throw SystemConnectionInRequestHandler::reachedFrom($description, $path);
            }
        }
    }

    /**
     * @return array<string, array{string, bool}> by service id, its description and whether its lazy references count
     */
    private function handlers(ContainerBuilder $container): array
    {
        $handlers = [];
        foreach (self::HANDLER_TAGS as $tag => $description) {
            foreach (array_keys($container->findTaggedServiceIds($tag)) as $id) {
                $handlers[$id] = [sprintf($description, $id), true];
            }
        }
        foreach ($container->findTaggedServiceIds(self::MESSAGE_HANDLER_TAG) as $id => $tags) {
            foreach ($tags as $attributes) {
                $bus = is_array($attributes) ? $attributes['bus'] ?? null : null;
                if (null === $bus || in_array($bus, self::REQUEST_BUSES, true)) {
                    $handlers[$id] = [sprintf('The request handler "%s"', $id), true];
                }
            }
        }
        if ($container->has(self::CONTROLLER_LOCATOR)) {
            $actions = $container->findDefinition(self::CONTROLLER_LOCATOR)->getArguments()[0] ?? [];
            foreach (is_array($actions) ? $actions : [] as $action => $locator) {
                foreach ($this->locatedServices($container, $locator) as $argument) {
                    $handlers[$argument] ??= [sprintf('An argument of the controller action "%s"', $action), false];
                }
            }
        }

        return $handlers;
    }

    /**
     * The services from $from to $target, or null when $target is out of reach; $lazy follows the lazy references of
     * $from too.
     *
     * @return list<string>|null
     */
    private function path(ContainerBuilder $container, string $from, string $target, bool $lazy): ?array
    {
        $from = $this->resolve($container, $from);
        $parents = [$from => null];
        $queue = [$from];
        while ([] !== $queue) {
            $id = array_shift($queue);
            if ($id === $target) {
                $path = [];
                for ($step = $id; null !== $step; $step = $parents[$step] ?? null) {
                    array_unshift($path, $step);
                }

                return $path;
            }
            if ('service_container' === $id || !$container->hasDefinition($id)) {
                continue;
            }
            $definition = $container->getDefinition($id);
            $references = ($lazy && $id === $from) || is_a((string) $definition->getClass(), ServiceLocator::class, true)
                ? $this->lazyReferences($definition)
                : $this->references($definition);
            foreach ($references as $reference) {
                $next = $this->resolve($container, $reference);
                if (!array_key_exists($next, $parents)) {
                    $parents[$next] = $id;
                    $queue[] = $next;
                }
            }
        }

        return null;
    }

    /**
     * The services a definition uses eagerly.
     *
     * @return list<string>
     */
    private function references(mixed $value): array
    {
        if ($value instanceof Reference) {
            return [(string) $value];
        }
        if ($value instanceof ServiceClosureArgument || $value instanceof ServiceLocatorArgument || $value instanceof IteratorArgument) {
            return [];
        }
        if ($value instanceof ArgumentInterface) {
            return $this->references($value->getValues());
        }
        if ($value instanceof Definition) {
            $factory = $value->getFactory();
            $configurator = $value->getConfigurator();

            return $this->references([
                $value->getArguments(),
                array_map(static fn(mixed $call): mixed => is_array($call) ? $call[1] ?? [] : [], $value->getMethodCalls()),
                $value->getProperties(),
                is_array($factory) ? $factory : [],
                is_array($configurator) ? $configurator : [],
            ]);
        }
        if (is_array($value)) {
            return array_merge(...array_values(array_map($this->references(...), $value)));
        }

        return [];
    }

    /**
     * The services that a service locator gives, through the locators it holds.
     *
     * @param array<string, true> $seen
     *
     * @return list<string>
     */
    private function locatedServices(ContainerBuilder $container, mixed $value, array &$seen = []): array
    {
        $services = [];
        foreach ($this->lazyReferences($value) as $id) {
            $id = $this->resolve($container, $id);
            if ('service_container' === $id || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $definition = $container->hasDefinition($id) ? $container->getDefinition($id) : null;
            if (null !== $definition && is_a((string) $definition->getClass(), ServiceLocator::class, true)) {
                array_push($services, ...$this->locatedServices($container, $definition, $seen));
            } else {
                $services[] = $id;
            }
        }

        return $services;
    }

    /**
     * The services a value refers to, lazily or not.
     *
     * @return list<string>
     */
    private function lazyReferences(mixed $value): array
    {
        if ($value instanceof Reference) {
            return [(string) $value];
        }
        if ($value instanceof ArgumentInterface) {
            return $this->lazyReferences($value->getValues());
        }
        if ($value instanceof Definition) {
            $factory = $value->getFactory();
            $configurator = $value->getConfigurator();

            return $this->lazyReferences([
                $value->getArguments(),
                array_map(static fn(mixed $call): mixed => is_array($call) ? $call[1] ?? [] : [], $value->getMethodCalls()),
                $value->getProperties(),
                is_array($factory) ? $factory : [],
                is_array($configurator) ? $configurator : [],
            ]);
        }
        if (is_array($value)) {
            return array_merge(...array_values(array_map($this->lazyReferences(...), $value)));
        }

        return [];
    }

    private function resolve(ContainerBuilder $container, string $id): string
    {
        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }

        return $id;
    }
}
