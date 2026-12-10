<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\DependencyInjection;

use GardenManager\Platform\Cqrs\DependencyInjection\BusMiddlewarePass;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(BusMiddlewarePass::class)]
final class BusMiddlewarePassTest extends TestCase
{
    public function testAcceptsTheBundlesMiddlewareAmongOthers(): void
    {
        $container = $this->container(
            [['id' => 'add_bus_name_stamp_middleware', 'arguments' => ['command.bus']], ...$this->commandChain(), ['id' => 'doctrine_close_connection', 'arguments' => []]],
            $this->queryChain(),
        );

        new BusMiddlewarePass()->process($container);

        self::assertTrue($container->hasParameter('command.bus.middleware'));
    }

    public function testRefusesAListThatDropsTheBundlesMiddleware(): void
    {
        $container = $this->container([['id' => 'doctrine_close_connection', 'arguments' => []]], $this->queryChain());

        $this->expectException(LogicException::class);
        new BusMiddlewarePass()->process($container);
    }

    public function testRefusesMiddlewareBetweenTheBundlesOwn(): void
    {
        $chain = $this->commandChain();
        array_splice($chain, 2, 0, [['id' => 'doctrine_ping_connection', 'arguments' => []]]);

        $this->expectException(LogicException::class);
        new BusMiddlewarePass()->process($this->container($chain, $this->queryChain()));
    }

    public function testRefusesAMissingBus(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('command.bus.middleware', $this->commandChain());

        $this->expectExceptionMessageIsOrContains('query.bus');
        new BusMiddlewarePass()->process($container);
    }

    /**
     * @return list<array{id: string, arguments: list<string>}>
     */
    private function commandChain(): array
    {
        return [
            ['id' => PlatformCqrsBundle::MESSAGE_KIND_MIDDLEWARE, 'arguments' => [Command::class]],
            ['id' => PermissionMiddleware::class, 'arguments' => []],
            ['id' => 'validation', 'arguments' => []],
            ['id' => 'doctrine_transaction', 'arguments' => []],
        ];
    }

    /**
     * @return list<array{id: string, arguments: list<string>}>
     */
    private function queryChain(): array
    {
        return [
            ['id' => PlatformCqrsBundle::MESSAGE_KIND_MIDDLEWARE, 'arguments' => [Query::class]],
            ['id' => PermissionMiddleware::class, 'arguments' => []],
        ];
    }

    /**
     * @param list<array{id: string, arguments: list<string>}> $command
     * @param list<array{id: string, arguments: list<string>}> $query
     */
    private function container(array $command, array $query): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('command.bus.middleware', $command);
        $container->setParameter('query.bus.middleware', $query);

        return $container;
    }
}
