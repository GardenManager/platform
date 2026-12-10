<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit;

use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlatformCqrsBundle::class)]
final class PlatformCqrsBundleTest extends TestCase
{
    public function testOrdersTheMiddlewareOfBothBuses(): void
    {
        $kind = static fn(string $message): array => ['id' => PlatformCqrsBundle::MESSAGE_KIND_MIDDLEWARE, 'arguments' => [$message]];

        self::assertSame([
            'command.bus' => [
                'middleware' => [$kind(Command::class), PermissionMiddleware::class, 'validation', 'doctrine_transaction'],
                'unwrap_exceptions' => true,
            ],
            'query.bus' => ['middleware' => [$kind(Query::class), PermissionMiddleware::class], 'unwrap_exceptions' => true],
        ], PlatformCqrsBundle::buses());
    }
}
