<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit;

use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantContext::class)]
#[CoversClass(TenantNotAvailable::class)]
final class TenantContextTest extends TestCase
{
    public function testExposesTheTenantItEntered(): void
    {
        $context = new TenantContext();
        $tenant = new Ulid();

        $context->enter($tenant);

        self::assertSame($tenant, $context->tenantId());
        self::assertSame($tenant, $context->current());
    }

    public function testReadingATenantLessContextThrowsTheDedicatedException(): void
    {
        $context = new TenantContext();
        $context->enterTenantLess('The route "home_landing"', 'The landing page comes before a tenant.');

        $this->expectException(TenantNotAvailable::class);
        $this->expectExceptionMessageIsOrContains('The route "home_landing" is tenant-less, so there is no tenant to read (The landing page comes before a tenant.).');

        $context->tenantId();
    }

    public function testReadingAnUnresolvedContextThrows(): void
    {
        $this->expectException(TenantNotAvailable::class);
        $this->expectExceptionMessageIsOrContains('No tenant was resolved for the current request or message.');

        new TenantContext()->tenantId();
    }

    public function testCurrentIsNullOutsideATenant(): void
    {
        $context = new TenantContext();
        self::assertNull($context->current());

        $context->enterTenantLess('The message', 'It belongs to no tenant.');

        self::assertNull($context->current());
    }

    public function testResetEmptiesTheContext(): void
    {
        $context = new TenantContext();
        $context->enter(new Ulid());

        $context->reset();

        self::assertNull($context->current());
        $this->expectExceptionMessageIsOrContains('No tenant was resolved');
        $context->tenantId();
    }

    public function testAResolvedContextTakesNoOtherTenantUntilItIsReset(): void
    {
        $context = new TenantContext();
        $first = new Ulid();
        $context->enter($first);

        foreach ([static fn() => $context->enter(new Ulid()), static fn() => $context->enterTenantLess('The route "x"', 'None.')] as $enter) {
            try {
                $enter();
                self::fail('A resolved context took another tenant.');
            } catch (LogicException $exception) {
                self::assertSame('The tenant context is already resolved; reset it before entering another.', $exception->getMessage());
            }
        }
        self::assertSame($first, $context->tenantId());

        $context->reset();
        $second = new Ulid();
        $context->enter($second);
        self::assertSame($second, $context->tenantId());
    }
}
