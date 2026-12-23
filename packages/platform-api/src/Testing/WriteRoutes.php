<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Testing;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Api\Concurrency\Versioned;
use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Checks that every POST and PATCH of a service uses the shared mechanisms, for the test of its routes.
 */
final readonly class WriteRoutes
{
    /**
     * @param bool $keys whether platform_api.idempotency is enabled
     */
    public function __construct(
        private KeyedRoutes $keyed,
        private bool $keys,
        private ?ResourceMetadataCollectionFactoryInterface $resources = null,
    ) {}

    /**
     * What is wrong with each POST that needs a key the service cannot take, each PATCH that does not compare the
     * version its If-Match names or whose ETag no GET of its path answers, and each exemption without its POST.
     *
     * @return array<string, string> problems by route name
     */
    public function violations(RouteCollection $routes): array
    {
        $violations = [];
        foreach ($this->keyed->exempt() as $name) {
            if (!in_array('POST', $routes->get($name)?->getMethods() ?? [], true)) {
                $violations[$name] = 'is exempt from the idempotency key and no POST.';
            }
        }
        foreach ($routes->all() as $name => $route) {
            $methods = $route->getMethods();
            if (([] === $methods || in_array('POST', $methods, true)) && $this->keyed->needKey('POST', $name) && !$this->keys) {
                $violations[$name] = 'takes a POST, but the service keeps no idempotency keys: enable platform_api.idempotency or exempt the route with a reason.';
            }
            if (!in_array('PATCH', $methods, true)) {
                continue;
            }
            if (!$this->comparesVersion($name, $route)) {
                $violations[$name] = sprintf('is a PATCH whose processor or controller does not take %s.', ExpectedVersion::class);
            } elseif (!$this->isReadWithTag($route, $routes)) {
                $violations[$name] = sprintf('is a PATCH of %s, but no GET of that path answers a %s resource.', $route->getPath(), Versioned::class);
            }
        }
        ksort($violations);

        return $violations;
    }

    private function comparesVersion(string $name, Route $route): bool
    {
        $class = $this->handler($name, $route);
        if (null === $class || !class_exists($class)) {
            return false;
        }
        foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ExpectedVersion::class === $type->getName()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The class of the processor of an API Platform operation, else of the controller.
     */
    private function handler(string $name, Route $route): ?string
    {
        $resource = $route->getDefault('_api_resource_class');
        $operation = $route->getDefault('_api_operation_name');
        if (null !== $this->resources && is_string($resource)) {
            $processor = $this->resources->create($resource)->getOperation(is_string($operation) ? $operation : $name)->getProcessor();

            return is_string($processor) ? $processor : null;
        }
        $controller = $route->getDefault('_controller');

        return is_string($controller) ? explode('::', $controller, 2)[0] : null;
    }

    private function isReadWithTag(Route $patch, RouteCollection $routes): bool
    {
        foreach ($routes->all() as $route) {
            $resource = $route->getDefault('_api_resource_class');
            if ($route->getPath() === $patch->getPath() && in_array('GET', $route->getMethods(), true) && is_string($resource) && is_a($resource, Versioned::class, true)
                && 'api_platform.action.not_exposed' !== $route->getDefault('_controller')) {
                return true;
            }
        }

        return false;
    }
}
