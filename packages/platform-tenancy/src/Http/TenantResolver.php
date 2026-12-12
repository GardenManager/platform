<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Http;

use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteKind;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;

/**
 * Resolves the tenant of every main request from its route: the tenant in the URL of a tenant-scoped route, none on
 * a tenant-less one. It resets the context first, so no tenant of an earlier request of the worker survives.
 *
 * A tenant that is no ULID in its canonical form is a 404. An unclassified route fails.
 */
final readonly class TenantResolver
{
    /**
     * After the firewall, which listens at 8.
     */
    public const int PRIORITY = 7;

    public function __construct(
        private TenantContext $context,
        private RouteClassifier $routes,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->context->reset();
        $attributes = $event->getRequest()->attributes;
        $route = $attributes->get('_route');
        if (!is_string($route)) {
            return;
        }
        $parameters = $attributes->get('_route_params');
        $parameters = is_array($parameters) ? $parameters : [];
        $tenancy = $this->routes->classifyMatch($route, [...$parameters, '_controller' => $attributes->get('_controller')]);

        if (RouteKind::Unclassified === $tenancy->kind) {
            throw new LogicException(sprintf('The route "%s" %s', $route, $tenancy->reason));
        }
        if (RouteKind::TenantLess === $tenancy->kind) {
            $this->context->enterTenantLess(sprintf('The route "%s"', $route), $tenancy->reason);

            return;
        }
        $this->context->enter(self::tenantId($parameters[$this->routes->prefix()->variable] ?? null));
    }

    private static function tenantId(mixed $value): Ulid
    {
        if (!is_string($value) || !Ulid::isValid($value, Ulid::FORMAT_BASE_32) || Ulid::fromString($value)->toString() !== $value) {
            throw new NotFoundHttpException('The tenant in the URL is no ULID.');
        }

        return Ulid::fromString($value);
    }
}
