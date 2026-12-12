<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Routing;

enum RouteKind: string
{
    case TenantScoped = 'tenant_scoped';
    case TenantLess = 'tenant_less';
    case Unclassified = 'unclassified';
}
