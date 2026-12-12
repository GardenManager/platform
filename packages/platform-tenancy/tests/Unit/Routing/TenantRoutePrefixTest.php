<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Routing;

use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantRoutePrefix::class)]
final class TenantRoutePrefixTest extends TestCase
{
    #[TestWith(['/v1/tenants/{tenantId}', 'tenantId'])]
    #[TestWith(['/t/{tenant}', 'tenant'])]
    #[TestWith(['/{tenant}', 'tenant'])]
    public function testTheLastSegmentIsTheVariableOfTheTenant(string $path, string $variable): void
    {
        $prefix = new TenantRoutePrefix($path);

        self::assertTrue(TenantRoutePrefix::isValid($path));
        self::assertSame($path, $prefix->path);
        self::assertSame($variable, $prefix->variable);
    }

    #[TestWith([''])]
    #[TestWith(['/v1/tenants'])]
    #[TestWith(['/v1/tenants/'])]
    #[TestWith(['v1/tenants/{tenantId}'])]
    #[TestWith(['/v1/tenants/{tenantId}/'])]
    #[TestWith(['/v1/{version}/tenants/{tenantId}'])]
    #[TestWith(['/v1/tenants/{tenantId}/gardens'])]
    #[TestWith(['/v1/tenants/{tenant-id}'])]
    public function testRefusesAnythingElse(string $path): void
    {
        self::assertFalse(TenantRoutePrefix::isValid($path));
        $this->expectException(InvalidArgumentException::class);

        new TenantRoutePrefix($path);
    }

    #[TestWith(['/t/{tenant}', true])]
    #[TestWith(['/t/{tenant}/gardens', true])]
    #[TestWith(['/t/{tenant}/gardens/{id}', true])]
    #[TestWith(['/t/{tenantId}', false])]
    #[TestWith(['/t/{tenant}s', false])]
    #[TestWith(['/t', false])]
    #[TestWith(['/', false])]
    #[TestWith(['/x/t/{tenant}', false])]
    public function testCoversTheRoutesUnderIt(string $routePath, bool $covered): void
    {
        self::assertSame($covered, new TenantRoutePrefix('/t/{tenant}')->covers($routePath));
    }
}
