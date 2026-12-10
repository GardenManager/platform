<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Health;

use GardenManager\Platform\Api\Health\HealthRouteLoader;
use GardenManager\Platform\Api\Health\LivenessController;
use GardenManager\Platform\Api\Health\ReadinessController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HealthRouteLoader::class)]
final class HealthRouteLoaderTest extends TestCase
{
    public function testLoadsTheLivenessAndReadinessRoutes(): void
    {
        $routes = new HealthRouteLoader()->load('.', HealthRouteLoader::TYPE);

        self::assertSame('/health/live', $routes->get('platform_api_liveness')?->getPath());
        self::assertSame(LivenessController::class, $routes->get('platform_api_liveness')->getDefault('_controller'));
        self::assertSame('/health/ready', $routes->get('platform_api_readiness')?->getPath());
        self::assertSame(ReadinessController::class, $routes->get('platform_api_readiness')->getDefault('_controller'));
    }

    public function testSupportsOnlyItsType(): void
    {
        self::assertTrue(new HealthRouteLoader()->supports('.', HealthRouteLoader::TYPE));
        self::assertFalse(new HealthRouteLoader()->supports('.', 'attribute'));
    }
}
