<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Messenger;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

#[CoversClass(QueryBus::class)]
final class QueryBusTest extends TestCase
{
    public function testReturnsTheResultOfTheHandler(): void
    {
        $bus = $this->bus(static fn(): int => 42);

        self::assertSame(42, $bus->ask(new CountProbesQuery(Principal::service('audit'))));
    }

    public function testThrowsTheHandlersOwnException(): void
    {
        $bus = $this->bus(static fn(): never => throw new LogicException('Handler failed.'));

        $this->expectExceptionObject(new LogicException('Handler failed.'));
        $bus->ask(new CountProbesQuery(Principal::service('audit')));
    }

    private function bus(callable $handler): QueryBus
    {
        return new QueryBus(new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([CountProbesQuery::class => [$handler]])),
        ]));
    }
}
