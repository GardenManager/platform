<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit;

use GardenManager\Platform\Persistence\TenantIdSetting;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantIdSetting::class)]
final class TenantIdSettingTest extends TestCase
{
    public function testTheTenantOfTheContextIsTheRfc4122FormOfItsUlid(): void
    {
        $context = new TenantContext();
        $tenant = new Ulid();
        $context->enter($tenant);

        $setting = new TenantIdSetting($context);

        self::assertSame('app.tenant_id', $setting->name());
        self::assertSame($tenant->toRfc4122(), $setting->value());
    }

    public function testOutsideATenantTheValueIsEmpty(): void
    {
        $context = new TenantContext();
        $context->enterTenantLess('The route "probe"', 'A probe.');

        self::assertSame('', new TenantIdSetting($context)->value());
        self::assertSame('', new TenantIdSetting(new TenantContext())->value());
    }
}
