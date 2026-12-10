<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Example\Domain\Exception;

use GardenManager\Identity\Example\Domain\Exception\ExampleNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(ExampleNotFound::class)]
final class ExampleNotFoundTest extends TestCase
{
    public function testIsANotFoundProblemThatKeepsTheTenantInTheLogContext(): void
    {
        $tenantId = new Ulid();
        $id = new Ulid();

        $exception = ExampleNotFound::inTenant($tenantId, $id);

        self::assertSame([404, 'example-not-found'], [$exception->status(), $exception->type()]);
        self::assertSame(sprintf('Example %s does not exist.', $id), $exception->getMessage());
        self::assertSame((string) $tenantId, $exception->context()['tenant_id'] ?? null);
    }
}
