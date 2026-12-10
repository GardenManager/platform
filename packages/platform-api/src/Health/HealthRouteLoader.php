<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Health;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes /health/live and /health/ready, imported with the type "platform_api_health".
 */
final class HealthRouteLoader extends Loader
{
    public const string TYPE = 'platform_api_health';

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('platform_api_liveness', new Route('/health/live', ['_controller' => LivenessController::class], methods: ['GET', 'HEAD']));
        $routes->add('platform_api_readiness', new Route('/health/ready', ['_controller' => ReadinessController::class], methods: ['GET', 'HEAD']));

        return $routes;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return self::TYPE === $type;
    }
}
