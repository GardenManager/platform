<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

/**
 * Derives the problems that a shared package answers for an operation. Every service with the tag TAG is asked.
 */
interface ProblemSource
{
    public const string TAG = 'platform_api.problem_source';

    /**
     * @return iterable<DeclaredProblem>
     */
    public function problems(ApiOperation $operation): iterable;
}
