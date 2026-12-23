<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Cqrs\OpenApi\OperationMessages;
use GardenManager\Platform\Tenancy\Routing\RouteKind;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;

/**
 * The 503 of a check that OpenFGA does not answer: that of the membership gate, or of a permission of a message.
 */
final readonly class PermissionCheckProblems implements ProblemSource
{
    public function __construct(
        private RouteTenancyTable $routes,
        private OperationMessages $messages,
    ) {}

    public function problems(ApiOperation $operation): iterable
    {
        if (RouteKind::TenantScoped === $this->routes->tenancy($operation->route)->kind || $this->messages->requirePermission($operation)) {
            yield DeclaredProblem::ofStatus(503);
        }
    }
}
