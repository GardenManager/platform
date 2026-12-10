<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\NoAuthentication;
use GardenManager\Platform\Cqrs\Exception\Unauthenticated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NoAuthentication::class)]
#[CoversClass(Unauthenticated::class)]
final class NoAuthenticationTest extends TestCase
{
    public function testAuthenticatesNoRequest(): void
    {
        try {
            new NoAuthentication()->get();
            self::fail('NoAuthentication returned a principal.');
        } catch (Unauthenticated $exception) {
            self::assertSame([401, 'unauthenticated'], [$exception->status(), $exception->type()]);
        }
    }
}
