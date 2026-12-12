<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Routing;

/**
 * How a route relates to the tenant: tenant-scoped, tenant-less with the reason it declares, or unclassified with
 * what is wrong.
 */
final readonly class RouteTenancy
{
    private function __construct(
        public RouteKind $kind,
        public string $reason,
    ) {}

    public static function tenantScoped(): self
    {
        return new self(RouteKind::TenantScoped, '');
    }

    public static function tenantLess(string $reason): self
    {
        return new self(RouteKind::TenantLess, $reason);
    }

    public static function unclassified(string $problem): self
    {
        return new self(RouteKind::Unclassified, $problem);
    }
}
