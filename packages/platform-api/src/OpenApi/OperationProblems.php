<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

/**
 * Every problem an operation can answer: those the shared packages derive and those the operation declares itself.
 */
final readonly class OperationProblems
{
    /**
     * @param iterable<ProblemSource> $sources
     */
    public function __construct(
        private iterable $sources,
    ) {}

    /**
     * @return array<string, DeclaredProblem> by type, in the order of the status and the type
     */
    public function of(ApiOperation $operation): array
    {
        $problems = [];
        foreach ($this->each($operation) as $problem) {
            $problems[$problem->type] = isset($problems[$problem->type]) ? $problems[$problem->type]->merge($problem) : $problem;
        }
        uasort($problems, static fn(DeclaredProblem $one, DeclaredProblem $other): int => [$one->status, $one->type] <=> [$other->status, $other->type]);

        return $problems;
    }

    /**
     * @return iterable<DeclaredProblem>
     */
    private function each(ApiOperation $operation): iterable
    {
        foreach ($this->sources as $source) {
            yield from $source->problems($operation);
        }
        foreach ($operation->problems as $problem) {
            yield is_int($problem) ? DeclaredProblem::ofStatus($problem) : DeclaredProblem::of($problem);
        }
    }
}
