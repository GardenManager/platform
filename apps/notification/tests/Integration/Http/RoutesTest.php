<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Integration\Http;

use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The service has the health endpoints and nothing else, neither a versioned API nor a route of a tenant.
 */
#[CoversNothing]
final class RoutesTest extends KernelTestCase
{
    public function testTheServiceExposesOnlyItsHealthEndpoints(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        $classifier = self::getContainer()->get(RouteClassifier::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertInstanceOf(RouteClassifier::class, $classifier);

        self::assertSame([], $classifier->violations($router->getRouteCollection()));
        self::assertSame(
            ['platform_api_liveness' => '/health/live', 'platform_api_readiness' => '/health/ready'],
            array_map(static fn(Route $route): string => $route->getPath(), $router->getRouteCollection()->all()),
        );
    }
}
