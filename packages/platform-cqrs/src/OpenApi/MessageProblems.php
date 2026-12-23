<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\OpenApi;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Api\OpenApi\ValidatedClasses;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Exception\Unauthenticated;

/**
 * The problems of dispatching the messages of an operation: no principal, the permission they require and, where the
 * operation reads a body, their validation.
 */
final readonly class MessageProblems implements ProblemSource
{
    public function __construct(
        private OperationMessages $messages,
        private ValidatedClasses $validated,
    ) {}

    public function problems(ApiOperation $operation): iterable
    {
        yield DeclaredProblem::of(Unauthenticated::class);
        if ($this->messages->requirePermission($operation)) {
            yield DeclaredProblem::of(PermissionDenied::class);
        }
        if (null !== $operation->input && array_any($this->messages->of($operation), $this->validated->has(...))) {
            yield DeclaredProblem::validationFailed();
        }
    }
}
