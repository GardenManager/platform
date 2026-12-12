<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every route is tenant-scoped, under /v1/tenants/{tenantId}, or declared tenant-less.
 */
#[CoversNothing]
final class RouteTenancyTest extends KernelTestCase
{
    public function testEveryRouteIsTenantScopedOrTenantLess(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        $classifier = self::getContainer()->get(RouteClassifier::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertInstanceOf(RouteClassifier::class, $classifier);

        self::assertSame([], $classifier->violations($router->getRouteCollection()));
        self::assertSame('/v1/tenants/{tenantId}', $classifier->prefix()->path);
    }
}
