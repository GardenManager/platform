<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Log;

use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(ContextTenantId::class)]
final class ContextTenantIdTest extends TestCase
{
    public function testNamesTheTenantAsTheUrlDoes(): void
    {
        $context = new TenantContext();
        $tenant = new Ulid();
        $context->enter($tenant);

        self::assertSame((string) $tenant, new ContextTenantId($context)->tenantId());
    }

    public function testNamesNoTenantOutsideOne(): void
    {
        $context = new TenantContext();
        $source = new ContextTenantId($context);
        self::assertNull($source->tenantId());

        $context->enterTenantLess('The route "home_landing"', 'Before a tenant.');

        self::assertNull($source->tenantId());
    }
}
