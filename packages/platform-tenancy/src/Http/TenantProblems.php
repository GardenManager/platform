<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Http;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Tenancy\Exception\TenantAccessRevoked;
use GardenManager\Platform\Tenancy\Routing\RouteKind;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;

/**
 * The refusals of the membership gate and the status gate for every tenant-scoped operation.
 */
final readonly class TenantProblems implements ProblemSource
{
    public function __construct(
        private RouteTenancyTable $routes,
        private bool $membershipGate,
        private bool $statusGate,
    ) {}

    public function problems(ApiOperation $operation): iterable
    {
        if (RouteKind::TenantScoped !== $this->routes->tenancy($operation->route)->kind) {
            return;
        }
        foreach ([...$this->membershipGate ? [TenantAccessRevoked::class] : [], ...$this->statusGate ? TenantStatusGate::PROBLEMS : []] as $problem) {
            yield DeclaredProblem::of($problem);
        }
    }
}
