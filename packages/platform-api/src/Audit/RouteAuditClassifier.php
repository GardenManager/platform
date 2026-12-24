<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The audit classification of every route: that of its API Platform operation, else of #[RouteAudit] on its controller
 * method or class, else the reason that the configuration gives for its name, its resource class or the whole
 * application. A route without one, or with one that does not fit it, is unclassified.
 */
final readonly class RouteAuditClassifier
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    /**
     * @param array<string, string> $notAuditedRoutes    reasons by route name
     * @param array<string, string> $notAuditedResources reasons by API Platform resource class
     * @param string|null           $notAudited          the reason why no route of the application is audited
     * @param bool                  $recordsReads        whether the application records the reads of its routes
     */
    public function __construct(
        private array $notAuditedRoutes = [],
        private array $notAuditedResources = [],
        private ?string $notAudited = null,
        private bool $recordsReads = false,
        private ?ResourceMetadataCollectionFactoryInterface $resources = null,
        private ?TenantPaths $tenants = null,
    ) {}

    /**
     * @return RouteAudit|string the classification, or what is wrong with the route
     */
    public function classify(string $name, Route $route): RouteAudit|string
    {
        $operation = $this->operation($name, $route);
        $declared = null === $operation ? self::declaredOn($route->getDefault('_controller')) : self::declaredIn($operation);
        $resource = $route->getDefault('_api_resource_class');
        $reason = $this->notAuditedRoutes[$name]
            ?? (is_string($resource) ? $this->notAuditedResources[$resource] ?? null : null)
            ?? $this->notAudited;

        return match (true) {
            $operation instanceof NotExposed => new RouteAudit(AuditClassification::NotAudited, reason: 'API Platform exposes no such item.'),
            null !== $declared && null !== $reason => 'declares an audit classification, and the configuration gives a reason not to audit it.',
            null !== $reason => new RouteAudit(AuditClassification::NotAudited, reason: $reason),
            null === $declared => 'has no audit classification.',
            default => $this->misfit($declared, $route, $operation) ?? $declared,
        };
    }

    /**
     * What is wrong with each route of the collection that has no fitting audit classification.
     *
     * @return array<string, string> problems by route name
     */
    public function violations(RouteCollection $routes): array
    {
        $violations = [];
        foreach ($routes->all() as $name => $route) {
            $audit = $this->classify($name, $route);
            if (is_string($audit)) {
                $violations[$name] = sprintf('%s %s', $route->getPath(), $audit);
            }
        }
        ksort($violations);

        return $violations;
    }

    private function misfit(RouteAudit $audit, Route $route, ?HttpOperation $operation): ?string
    {
        $methods = $route->getMethods();
        if (AuditClassification::Write === $audit->classification) {
            return [] === $methods || [] !== array_intersect($methods, self::SAFE_METHODS) ? 'takes a method that only reads, and is classified as a write.' : null;
        }
        if (!$audit->classification->isRead()) {
            return null;
        }
        if ([] === $methods || [] !== array_diff($methods, [...self::SAFE_METHODS, 'POST'])) {
            return 'takes a method other than GET and POST, and is classified as a read.';
        }
        if (!$this->recordsReads) {
            return 'is classified as a read, but the application records none: it needs PlatformAuditBundle.';
        }
        if (AuditClassification::StandardRead === $audit->classification && false === $this->tenants?->covers($route->getPath())) {
            return 'is classified as a standard read, but belongs to no tenant, whose audit log would hold it.';
        }
        if (null !== $audit->id && !in_array($audit->id, $route->compile()->getPathVariables(), true)) {
            return sprintf('has no path variable {%s}, which its audit classification names.', $audit->id);
        }
        if (null === $operation) {
            return null;
        }
        $output = $operation->getOutput();
        $class = is_array($output) && is_string($output['class'] ?? null) ? $output['class'] : $operation->getClass();
        if (!is_string($class) || !is_a($class, ReportsRead::class, true)) {
            return sprintf('is classified as a read, but its resource %s does not implement %s.', $class ?? '', ReportsRead::class);
        }
        foreach ($audit->filters as $filter) {
            if (true !== $operation->getParameters()?->has($filter)) {
                return sprintf('has no query parameter "%s", which its audit classification names.', $filter);
            }
        }

        return null;
    }

    private function operation(string $name, Route $route): ?HttpOperation
    {
        $resource = $route->getDefault('_api_resource_class');
        if (null === $this->resources || !is_string($resource)) {
            return null;
        }
        $operationName = $route->getDefault('_api_operation_name');
        $operation = $this->resources->create($resource)->getOperation(is_string($operationName) ? $operationName : $name);

        return $operation instanceof HttpOperation ? $operation : null;
    }

    private static function declaredIn(HttpOperation $operation): ?RouteAudit
    {
        $declared = $operation->getExtraProperties()[RouteAudit::PROPERTY] ?? null;

        return match (true) {
            $declared instanceof RouteAudit => $declared,
            AuditClassification::Write === $declared => new RouteAudit(AuditClassification::Write),
            default => null,
        };
    }

    /**
     * #[RouteAudit] on the method of a controller, else on its class.
     */
    private static function declaredOn(mixed $controller): ?RouteAudit
    {
        if (is_string($controller)) {
            $controller = explode('::', $controller, 2);
        }
        $class = is_array($controller) ? $controller[0] ?? null : null;
        $method = is_array($controller) ? $controller[1] ?? '__invoke' : null;
        if (!is_string($class) || !is_string($method) || !class_exists($class)) {
            return null;
        }
        $reflection = new ReflectionClass($class);
        $attributes = [
            ...$reflection->hasMethod($method) ? $reflection->getMethod($method)->getAttributes(RouteAudit::class) : [],
            ...$reflection->getAttributes(RouteAudit::class),
        ];
        $first = $attributes[0] ?? null;

        return $first instanceof ReflectionAttribute ? $first->newInstance() : null;
    }
}
