<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Http;

use GardenManager\Platform\Tenancy\Exception\TenantAccessRevoked;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use GardenManager\Platform\Tenancy\Routing\RouteKind;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\Status\MemberTenantStatuses;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;

/**
 * Resolves the tenant of every main request from the name of its route, which keeps the tenancy the route declares:
 * the tenant in the URL of a tenant-scoped route, none on a tenant-less one. It resets the context first, so no
 * tenant of an earlier request of the worker survives.
 *
 * The membership gate then lets a tenant-scoped request in only for a member of its tenant, before the request
 * transaction begins, and refuses any other with TenantAccessRevoked. A principal whom MemberTenantStatuses knows to
 * belong to the tenant gets the problem of its status instead, when the tenant is not active. An application without the
 * gate passes no membership.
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
        private RouteTenancyTable $routes,
        private TenantRoutePrefix $prefix,
        private ?TenantMembership $membership = null,
        private ?MemberTenantStatuses $memberStatuses = null,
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
        $tenancy = $this->routes->tenancy($route);

        if (RouteKind::Unclassified === $tenancy->kind) {
            throw new LogicException(sprintf('The route "%s" %s', $route, $tenancy->reason));
        }
        if (RouteKind::TenantLess === $tenancy->kind) {
            $this->context->enterTenantLess(sprintf('The route "%s"', $route), $tenancy->reason);

            return;
        }
        $parameters = $attributes->get('_route_params');
        $tenantId = self::tenantId(is_array($parameters) ? $parameters[$this->prefix->variable] ?? null : null);
        $this->context->enter($tenantId);
        if (null !== $this->membership && !$this->membership->admits($tenantId)) {
            $status = $this->memberStatuses?->statusForMember($tenantId);
            if (null !== $status) {
                TenantStatusGate::assertActive($tenantId, $status);
            }

            throw TenantAccessRevoked::tenant($tenantId, $this->membership->permission());
        }
    }

    private static function tenantId(mixed $value): Ulid
    {
        if (!is_string($value) || !Ulid::isValid($value, Ulid::FORMAT_BASE_32) || Ulid::fromString($value)->toString() !== $value) {
            throw new NotFoundHttpException('The tenant in the URL is no ULID.');
        }

        return Ulid::fromString($value);
    }
}
