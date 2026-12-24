<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\OpenApi;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\RateLimit\WithoutValkey;

/**
 * The 429 of a limited operation, and the 503 of one that is refused without Valkey.
 */
final readonly class RateLimitProblems implements ProblemSource
{
    /**
     * @param array<string, string> $routes the value of WithoutValkey by route name
     */
    public function __construct(
        private array $routes,
    ) {}

    public function problems(ApiOperation $operation): iterable
    {
        $withoutValkey = $this->routes[$operation->route] ?? null;
        if (null === $withoutValkey) {
            return;
        }
        yield DeclaredProblem::ofStatus(429);
        if (WithoutValkey::Refuse->value === $withoutValkey) {
            yield DeclaredProblem::ofStatus(503);
        }
    }
}
