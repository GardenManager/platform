<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Routing;

enum RouteKind
{
    case TenantScoped;
    case TenantLess;
    case Unclassified;
}
