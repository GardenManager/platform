<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Routing;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Routing\RouteCollection;

/**
 * Classifies every route as tenant-scoped or tenant-less.
 *
 * A route is tenant-scoped when it is under the tenant prefix and has its variable. It is tenant-less when
 * #[TenantLess] marks its controller method or class or its API Platform resource class, or when tenant_less_routes
 * gives a reason for its name or tenant_less_resources for its resource class, as for the routes of other bundles.
 * A route that is both, or neither, is unclassified.
 */
final class RouteClassifier
{
    public const string API_RESOURCE_CLASS = '_api_resource_class';

    /**
     * @var array<string, RouteTenancy>
     */
    private array $matched = [];

    /**
     * @param array<string, string> $tenantLessRoutes    reasons by route name
     * @param array<string, string> $tenantLessResources reasons by API Platform resource class
     */
    public function __construct(
        private readonly TenantRoutePrefix $prefix,
        private readonly array $tenantLessRoutes = [],
        private readonly array $tenantLessResources = [],
    ) {}

    public function prefix(): TenantRoutePrefix
    {
        return $this->prefix;
    }

    /**
     * The tenancy of a route the router matched, from its parameters with the controller; kept for the next request.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function classifyMatch(string $route, array $parameters): RouteTenancy
    {
        return $this->matched[$route] ??= $this->classify($route, array_key_exists($this->prefix->variable, $parameters), $parameters);
    }

    /**
     * What is wrong with each route of the collection that is not exactly one of tenant-scoped and tenant-less.
     *
     * @return array<string, string> problems by route name
     */
    public function violations(RouteCollection $routes): array
    {
        $violations = [];
        foreach ($routes->all() as $name => $route) {
            $covered = $this->prefix->covers($route->getPath());
            if ($covered !== in_array($this->prefix->variable, $route->compile()->getPathVariables(), true)) {
                $violations[$name] = sprintf('%s has the tenant variable {%s} outside the prefix %s.', $route->getPath(), $this->prefix->variable, $this->prefix->path);
                continue;
            }
            $tenancy = $this->classify($name, $covered, $route->getDefaults());
            if (RouteKind::Unclassified === $tenancy->kind) {
                $violations[$name] = sprintf('%s %s', $route->getPath(), $tenancy->reason);
            }
        }
        ksort($violations);

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $defaults
     */
    private function classify(string $route, bool $scoped, array $defaults): RouteTenancy
    {
        $resource = $defaults[self::API_RESOURCE_CLASS] ?? null;
        $reason = $this->tenantLessRoutes[$route]
            ?? (is_string($resource) ? $this->tenantLessResources[$resource] ?? null : null)
            ?? self::declaredReason($defaults['_controller'] ?? null)
            ?? self::declaredReason($resource);

        return match (true) {
            $scoped && null !== $reason => RouteTenancy::unclassified(sprintf('is under the tenant prefix %s and declared tenant-less.', $this->prefix->path)),
            $scoped => RouteTenancy::tenantScoped(),
            null !== $reason => RouteTenancy::tenantLess($reason),
            default => RouteTenancy::unclassified(sprintf('is neither under the tenant prefix %s nor declared #[TenantLess].', $this->prefix->path)),
        };
    }

    /**
     * The reason of #[TenantLess] on a controller method, else on its class or on a resource class.
     */
    private static function declaredReason(mixed $target): ?string
    {
        $callable = match (true) {
            is_string($target) => $target,
            is_array($target) && 2 === count($target) && is_string($target[0] ?? null) && is_string($target[1] ?? null) => $target[0] . '::' . $target[1],
            default => null,
        };
        if (null === $callable) {
            return null;
        }
        $separator = strpos($callable, '::');
        $class = false === $separator ? $callable : substr($callable, 0, $separator);
        $method = false === $separator ? '__invoke' : substr($callable, $separator + 2);
        if (!class_exists($class)) {
            return null;
        }
        $reflection = new ReflectionClass($class);
        $attributes = [
            ...$reflection->hasMethod($method) ? $reflection->getMethod($method)->getAttributes(TenantLess::class) : [],
            ...$reflection->getAttributes(TenantLess::class),
        ];
        $first = $attributes[0] ?? null;

        return $first instanceof ReflectionAttribute ? $first->newInstance()->reason : null;
    }
}
