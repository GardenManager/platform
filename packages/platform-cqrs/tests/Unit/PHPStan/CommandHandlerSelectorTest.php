<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\PHPStan;

use GardenManager\Platform\Cqrs\PHPStan\CommandHandlerSelector;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\MethodLevelHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\NamedCommandBusHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\NamedCommandBusMethodHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\PlainService;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\PositionalCommandBusHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\PositionalCommandBusMethodHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\QueryAndCommandBusHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\QueryBusHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\SealedHandler;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(CommandHandlerSelector::class)]
final class CommandHandlerSelectorTest extends PHPStanTestCase
{
    /** @return iterable<string, array{class-string, bool}> */
    public static function classes(): iterable
    {
        yield 'class attribute with a named bus' => [NamedCommandBusHandler::class, true];
        yield 'class attribute with a positional bus' => [PositionalCommandBusHandler::class, true];
        yield 'method attribute with a named bus' => [NamedCommandBusMethodHandler::class, true];
        yield 'method attribute with a positional bus' => [PositionalCommandBusMethodHandler::class, true];
        yield 'command bus among other handler attributes' => [QueryAndCommandBusHandler::class, true];
        yield 'class and method attributes of another bus' => [QueryBusHandler::class, false];
        yield 'class attribute without a bus' => [SealedHandler::class, false];
        yield 'method attribute without a bus' => [MethodLevelHandler::class, false];
        yield 'no handler attribute' => [PlainService::class, false];
    }

    /** @param class-string $class */
    #[DataProvider('classes')]
    public function testMatchesOnlyHandlersOfTheCommandBus(string $class, bool $expected): void
    {
        $reflection = self::createReflectionProvider()->getClass($class);

        self::assertSame($expected, new CommandHandlerSelector()->matches($reflection));
    }
}
