<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\OpenApi;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ProblemSource;

final readonly class FixedProblems implements ProblemSource
{
    /**
     * @param list<DeclaredProblem> $problems
     */
    public function __construct(private array $problems) {}

    public function problems(ApiOperation $operation): iterable
    {
        return $this->problems;
    }
}
