<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\DependencyInjection;

use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Fails when an application's own middleware list for command.bus or query.bus lacks the bundle's middleware,
 * in its order and without anything between them. Runs before MessengerPass reads and removes the lists.
 */
final class BusMiddlewarePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (PlatformCqrsBundle::buses() as $bus => $config) {
            $required = array_map(
                static fn(string|array $middleware): array => is_string($middleware)
                    ? ['id' => $middleware, 'arguments' => []]
                    : $middleware,
                $config['middleware'],
            );
            $parameter = $bus . '.middleware';
            $configured = $container->hasParameter($parameter) ? $container->getParameter($parameter) : null;
            if (!is_array($configured) || !$this->contains(array_values($configured), $required)) {
                throw new LogicException(sprintf(
                    'The middleware of %s must contain %s in this order and without anything between them.',
                    $bus,
                    implode(', ', array_column($required, 'id')),
                ));
            }
        }
    }

    /**
     * @param list<mixed>                                       $configured
     * @param list<array{id: string, arguments: list<string>}> $required
     */
    private function contains(array $configured, array $required): bool
    {
        $ids = array_map(static fn(mixed $item): array => is_array($item) ? [$item['id'] ?? null, $item['arguments'] ?? []] : [$item, []], $configured);
        $wanted = array_map(static fn(array $item): array => [$item['id'], $item['arguments']], $required);
        for ($start = 0; $start + count($wanted) <= count($ids); ++$start) {
            if (array_slice($ids, $start, count($wanted)) === $wanted) {
                return true;
            }
        }

        return false;
    }
}
